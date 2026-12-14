<?php

namespace Tests\Feature;

use App\Models\OrderDisputeEvent;
use App\Models\TelegramBot;
use App\Models\User;
use App\Services\OrderDisputeService;
use App\Services\TelegramNotificationSettings;
use App\Support\TelegramNotificationKind;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class TelegramNotificationScheduleTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    public function test_unshipped_digest_uses_the_configured_days_template_and_enabled_switch(): void
    {
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->fakeMerchantTelegram();
        $this->makeOrder('SSC-OLDER', 'M-OLDER', ['status' => 'paid', 'paid_at' => now()->subDays(3), 'settlement_mode' => 'shipped']);
        $this->makeOrder('SSC-SECOND', 'M-SECOND', [
            'payment_type' => 'crypto', 'status' => 'paid', 'normal_status' => 'paid', 'paid_at' => now()->subDays(4),
        ]);
        $this->makeOrder('SSC-RECENT', 'M-RECENT', ['status' => 'paid', 'paid_at' => now()->subDays(2)]);
        $this->makeOrder('SSC-DONE', 'M-DONE', ['status' => 'completed', 'paid_at' => now()->subDays(5), 'settlement_mode' => 'immediate']);
        $settings = app(TelegramNotificationSettings::class);
        $rule = [
            'enabled' => false, 'template' => "Unshipped :count / :hours hours\n\n[orders]\nOrder :order.order_no / :order.merchant_order_no\n[/orders]\nPlease ship soon.",
            'unshipped_days' => 3, 'send_time' => '08:45',
        ];
        $settings->save(TelegramNotificationKind::UnshippedOverdue, $rule);

        $this->artisan('orders:notify-unshipped-overdue')->assertSuccessful();
        Http::assertNothingSent();

        $settings->save(TelegramNotificationKind::UnshippedOverdue, [...$rule, 'enabled' => true]);
        $this->artisan('orders:notify-unshipped-overdue')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['chat_id'] === 'merchant-chat'
            && $request['text'] === "Unshipped 2 / 72 hours\n\nOrder SSC-SECOND / M-SECOND\n\nOrder SSC-OLDER / M-OLDER\nPlease ship soon.");
    }

    public function test_unshipped_digest_skips_merchants_with_only_payment_based_settlement_orders(): void
    {
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->fakeMerchantTelegram();
        $this->makeOrder('SSC-PENDING', 'M-PENDING', [
            'status' => 'pending_settlement', 'paid_at' => now()->subDays(12),
            'settlement_mode' => 'immediate', 'settlement_days' => 15,
        ]);
        $this->makeOrder('SSC-CRYPTO', 'M-CRYPTO', [
            'payment_type' => 'crypto', 'paid_at' => now()->subDays(12),
            'status' => 'pending_settlement', 'normal_status' => 'pending_settlement',
        ]);

        $this->artisan('orders:notify-unshipped-overdue')
            ->expectsOutput('No overdue unshipped orders.')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_unshipped_digest_excludes_deleted_orders_and_waits_for_full_combined_payment(): void
    {
        $this->freezeTime();
        $this->setupCombinedPayments();
        $this->fakeMerchantTelegram();
        $overdue = ['status' => 'paid', 'paid_at' => now()->subDays(12), 'settlement_mode' => 'shipped'];
        $this->makeOrder('SSC-DELETED', 'M-DELETED', $overdue)->delete();
        $parent = $this->combinedParent(['status' => 'partially_paid']);
        $this->makeOrder('SSC-CHILD', 'M-CHILD', [
            ...$overdue, 'combined_order_id' => $parent->id, 'combined_sequence' => 1,
        ]);
        $deletedParent = $this->combinedParent(['status' => 'paid']);
        $this->makeOrder('SSC-ORPHAN', 'M-ORPHAN', [
            ...$overdue, 'combined_order_id' => $deletedParent->id, 'combined_sequence' => 1,
        ]);
        $deletedParent->delete();

        $this->artisan('orders:notify-unshipped-overdue')->assertSuccessful();
        Http::assertNothingSent();

        $parent->update(['status' => 'paid', 'paid_at' => now()]);
        $this->artisan('orders:notify-unshipped-overdue')
            ->expectsOutput('Notified 1 merchant(s); 1 order(s) overdue.')
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['chat_id'] === 'merchant-chat'
            && str_contains($request['text'], 'SSC-CHILD'));
    }

    public function test_dispute_sweep_uses_the_configured_window_and_preserves_skipped_events(): void
    {
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $operator = User::factory()->create();
        $events = [];

        foreach (['inside' => 3, 'boundary' => 6, 'outside' => 7, 'expired' => -1, 'reminded' => 1, 'closed' => 1] as $name => $hours) {
            $order = $this->makeOrder('SSC-'.$name, 'M-'.$name);
            $events[$name] = OrderDisputeEvent::create([
                'merchant_id' => $this->merchant->id, 'order_id' => $order->id, 'order_no' => $order->order_no,
                'event_no' => 'CASE-'.$name, 'status' => $name === 'closed' ? 'closed' : 'processing',
                'reason' => 'Review', 'final_action' => 'refund', 'frozen_amount' => '100.00',
                'deadline_value' => 24, 'deadline_unit' => 'hours', 'deadline_hours' => 24,
                'opened_by' => $operator->id, 'opened_at' => now()->subDay(), 'due_at' => now()->addHours($hours),
                'reminded_at' => $name === 'reminded' ? now()->subHour() : null,
            ]);
        }

        $settings = app(TelegramNotificationSettings::class);
        $rule = ['enabled' => false, 'template' => '', 'reminder_hours' => 6];
        $settings->save(TelegramNotificationKind::OrderDisputeDueSoon, $rule);
        $this->mock(OrderDisputeService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('sendDueReminder'));
        $this->artisan('order-disputes:send-reminders')->assertSuccessful();
        $this->assertNull($events['inside']->refresh()->reminded_at);

        $settings->save(TelegramNotificationKind::OrderDisputeDueSoon, [...$rule, 'enabled' => true]);
        $this->mock(OrderDisputeService::class, function (MockInterface $mock) use ($events): void {
            foreach (['inside', 'boundary'] as $name) {
                $mock->shouldReceive('sendDueReminder')->once()
                    ->withArgs(fn (OrderDisputeEvent $event): bool => $event->is($events[$name]));
            }
        });
        $this->artisan('order-disputes:send-reminders')->assertSuccessful();
    }

    public function test_daily_digest_schedule_reads_saved_time_changes_in_the_system_timezone(): void
    {
        config(['app.timezone' => 'Asia/Shanghai']);
        $settings = app(TelegramNotificationSettings::class);
        $rule = ['enabled' => true, 'template' => '', 'unshipped_days' => 3, 'send_time' => '08:45'];
        $settings->save(TelegramNotificationKind::UnshippedOverdue, $rule);
        $event = collect(app(Schedule::class)->events())->first(
            fn ($event): bool => str_contains((string) $event->command, 'orders:notify-unshipped-overdue'),
        );

        $this->assertNotNull($event);
        $this->travelTo('2026-11-16 08:44:00');
        $this->assertFalse($event->filtersPass($this->app));
        $this->travelTo('2026-11-16 08:45:00');
        $this->assertTrue($event->filtersPass($this->app));

        $settings->save(TelegramNotificationKind::UnshippedOverdue, [...$rule, 'send_time' => '09:30']);
        $this->assertFalse($event->filtersPass($this->app));
        $this->travelTo('2026-11-16 09:30:00');
        $this->assertTrue($event->filtersPass($this->app));
    }

    private function fakeMerchantTelegram(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        TelegramBot::create([
            'merchant_id' => $this->merchant->id, 'bot_token' => 'test-token',
            'chat_id' => 'merchant-chat', 'is_enabled' => true,
        ]);
    }
}
