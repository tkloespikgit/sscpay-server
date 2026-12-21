<?php

namespace Tests\Feature;

use AchyutN\FilamentLogViewer\Contracts\LogProvider;
use AchyutN\FilamentLogViewer\Enums\LogLevel;
use App\Filament\Pages\LogViewer;
use App\Filament\Pages\PlatformMonitoring;
use App\Filament\Resources\ChargebackAlerts\ChargebackAlertResource;
use App\Filament\Resources\OrderDisputeEventResource;
use App\Filament\Resources\OrderResource;
use App\Jobs\PlatformQueueProbe;
use App\Jobs\SendOrderNotificationJob;
use App\Livewire\PlatformMonitorBell;
use App\Models\ExchangeRate;
use App\Models\MerchantFundFreeze;
use App\Models\Order;
use App\Models\OrderAccountingTask;
use App\Models\OrderNotificationAttempt;
use App\Models\OrderSettlement;
use App\Models\PlatformMonitorAlert;
use App\Models\SystemConfig;
use App\Models\TelegramBot;
use App\Models\User;
use App\Services\OrderPaymentStatusService;
use App\Services\PlatformMonitoring\BusinessReadings;
use App\Services\PlatformMonitoring\ExchangeRateReadings;
use App\Services\PlatformMonitoring\MonitorCatalog;
use App\Services\PlatformMonitoring\MonitorStore;
use App\Services\PlatformMonitoring\MonitorTransport;
use App\Services\PlatformMonitoring\OpsDelivery;
use App\Services\PlatformMonitoring\PaymentStatusDiscrepancies;
use App\Services\PlatformMonitoring\QueueReadings;
use App\Support\PlatformMonitoringSettings;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class PlatformMonitoringTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    public function test_only_enabled_super_admins_can_access_the_admin_page(): void
    {
        Filament::setCurrentPanel('admin');

        $this->get(PlatformMonitoring::getUrl())->assertRedirect();

        $this->actingAs(User::factory()->create(['is_super_admin' => false, 'status' => true]));
        $this->get(PlatformMonitoring::getUrl())->assertForbidden();
        Livewire::test(PlatformMonitorBell::class)->assertDontSeeHtml('platform-monitor-bell-trigger');
        Livewire::test(PlatformMonitoring::class)->assertForbidden();

        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        Livewire::test(PlatformMonitoring::class)->assertOk()->assertSee(__('platform_monitoring.overview'))
            ->call('selectTab', 'queues')->assertSeeInOrder(['SendOrderNotificationJob', 'SendPaymentLinkJob', 'QueryCryptoAddressCheck', 'SyncSiteProductsJob', 'NotifyAdConversionJob'])
            ->call('selectTab', 'business')->assertSee(__('platform_monitoring.business.disputes'))
            ->assertSee(__('platform_monitoring.business_count'))
            ->assertSeeHtml('class="platform-monitor-business-action"');

        $this->get(PlatformMonitoring::getUrl())->assertOk();
        $this->assertNotContains(PlatformMonitoring::class, Filament::getPanel('merchant')->getPages());
    }

    public function test_a_fresh_install_keeps_monitoring_jobs_and_webhooks_off(): void
    {
        Http::preventStrayRequests();
        Queue::fake();

        $this->assertFalse(PlatformMonitoringSettings::enabled());
        $this->assertFalse(PaymentStatusDiscrepancies::enabled());

        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event->description === 'platform:scheduler-heartbeat'
            || str_contains($event->command ?? '', 'platform:monitor'));
        $this->assertCount(4, $events);
        foreach ($events as $event) {
            $this->assertFalse($event->filtersPass($this->app));
        }

        $this->artisan('platform:monitor')->assertSuccessful();
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        $this->artisan('platform:monitor', ['--recheck-payments' => true])->assertSuccessful();
        $this->postJson(route('platform-monitoring.external', ['monitor' => 'scheduler']))->assertNotFound();
        $this->postJson(route('platform-monitoring.hetrixtools'))->assertNotFound();

        $this->assertDatabaseCount('platform_monitor_readings', 0);
        $this->assertDatabaseCount('platform_monitor_alerts', 0);
        $this->assertDatabaseCount('platform_monitor_deliveries', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_overview_prioritizes_and_filters_monitor_states(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $store = app(MonitorStore::class);
        $store->observe('accounting', 'healthy', at: now()->subMinutes(4));
        $store->observe('settlement', 'critical', ['count' => 8], immediate: true);

        Livewire::test(PlatformMonitoring::class)
            ->assertSee(__('platform_monitoring.monitor_paused_hint'))
            ->assertSeeInOrder([__('platform_monitoring.monitors.settlement'), __('platform_monitoring.monitors.accounting')])
            ->assertSee(__('platform_monitoring.states.stale'))
            ->assertSee(__('platform_monitoring.states.unconfigured'))
            ->assertSee(__('platform_monitoring.states.awaiting'))
            ->set('overviewFilter', 'critical')
            ->assertSee(__('platform_monitoring.monitors.settlement'))
            ->assertDontSee(__('platform_monitoring.monitors.accounting'));
    }

    public function test_overview_preserves_both_sources_when_local_scheduler_recovers_first(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $store = app(MonitorStore::class);
        $store->observe('external:scheduler', 'critical', at: now()->subMinute(), external: true);
        $store->observe('scheduler', 'healthy', ['probe' => 'accepted']);

        $html = Livewire::test(PlatformMonitoring::class)->set('overviewFilter', 'critical')->html();
        $doc = new \DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($doc);
        $row = $xpath->query('//tr[@*[name()="wire:key"]="monitor-scheduler"]');
        $this->assertSame(1, $row->length);
        $this->assertStringContainsString(__('platform_monitoring.states.healthy'), $xpath->evaluate('string(td[@data-monitor-source="local"])', $row->item(0)));
        $this->assertStringContainsString(__('platform_monitoring.states.critical'), $xpath->evaluate('string(td[@data-monitor-source="external"])', $row->item(0)));
    }

    public function test_overview_uses_collector_time_and_links_abnormal_probes_to_their_queue(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $store = app(MonitorStore::class);
        $collectedAt = now()->subMinute();
        $store->observe('collector', 'healthy', at: $collectedAt);
        $store->observe('scheduler', 'healthy');
        $store->observe('worker:low', 'critical', immediate: true);

        $alertsUrl = PlatformMonitoring::getUrl(['tab' => 'alerts', 'state' => 'all', 'monitor' => 'worker:low']);
        $queueUrl = PlatformMonitoring::getUrl(['tab' => 'queues', 'queue' => 'low']);
        $page = Livewire::test(PlatformMonitoring::class)
            ->assertSeeInOrder([
                __('platform_monitoring.monitor_on'),
                $collectedAt->toDateTimeString(),
                __('platform_monitoring.unresolved_alerts'),
            ])
            ->assertSeeHtml('href="'.e($alertsUrl).'"')
            ->assertSeeHtml('href="'.e($queueUrl.'#queue-low').'"')
            ->assertSeeInOrder(['wire:key="monitor-worker:low"', 'wire:key="monitor-scheduler"'], escape: false);

        $externalStatusCount = fn (string $html): int => substr_count($html, __('platform_monitoring.states.unconfigured'));
        $collapsedCount = $externalStatusCount($page->html());
        $page->set('showUnconfiguredExternal', true)
            ->assertSee(__('platform_monitoring.collapse_unconfigured_external'));
        $this->assertGreaterThan($collapsedCount, $externalStatusCount($page->html()));

        $this->get($queueUrl)->assertOk()->assertSeeHtml('id="queue-low"')->assertDontSeeHtml('id="queue-notifications"');
        $this->get($alertsUrl)->assertOk()
            ->assertSee(__('platform_monitoring.monitor_filter', ['name' => MonitorCatalog::label('worker:low')]));
    }

    public function test_overview_keeps_active_external_incidents_separate_from_unavailable_local_readings(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($admin);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $store = app(MonitorStore::class);
        $store->observe('scheduler', 'healthy', at: now()->subMinutes(5));
        $store->observe('accounting', 'healthy', at: now()->subMinutes(5));
        $store->observe('external:scheduler', 'critical', external: true);
        $alert = PlatformMonitorAlert::query()->sole();

        $overview = Livewire::test(PlatformMonitoring::class)
            ->assertSee(__('platform_monitoring.active_incident_count', ['count' => 1]))
            ->assertSee(__('platform_monitoring.external_critical_count', ['count' => 1]))
            ->assertSee(__('platform_monitoring.scheduler_stale_hint'))
            ->call('openAlert', $alert->id)
            ->assertSet('tab', 'overview')
            ->assertSee(__('platform_monitoring.external_alert_delivery'))
            ->assertSee(__('platform_monitoring.diagnosis.scheduler_heartbeat_missing.reason'))
            ->assertDontSee(__('platform_monitoring.sscpay_delivery'))
            ->call('claimAlert', $alert->id)
            ->assertSee($admin->name);

        $this->assertSame('assigned', $alert->fresh()->status);
        $store->observe('external:scheduler', 'healthy', immediate: true, external: true);
        $overview->call('closeAlert')->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.active_incident_count', ['count' => 0]))
            ->assertDontSee(__('platform_monitoring.external_critical_count', ['count' => 1]))
            ->assertSee(__('platform_monitoring.recent_recovery'))
            ->assertSee(__('platform_monitoring.states.resolved'))
            ->assertSee(__('platform_monitoring.scheduler_stale_hint'));
    }

    public function test_quick_diagnosis_uses_fresh_worker_evidence_and_flags_stale_snapshots(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $store = app(MonitorStore::class);
        $job = 'queue:notifications:SendOrderNotificationJob';
        $store->observe($job, 'critical', ['stage' => 'waiting', 'count' => 12, 'seconds' => 1200]);
        $store->observe('worker:notifications', 'critical', ['seconds' => 300]);
        $store->observe('accounting', 'healthy');
        $store->observe('settlement', 'healthy');
        $alert = PlatformMonitorAlert::query()->where('key', $job)->sole();
        $workerReason = __('platform_monitoring.diagnosis.worker_not_consuming.reason', ['queue' => 'notifications']);

        $page = Livewire::test(PlatformMonitoring::class)
            ->assertSee(__('platform_monitoring.diagnose'))
            ->call('openAlert', $alert->id)
            ->assertSee($workerReason)
            ->assertSee(__('platform_monitoring.worker', ['queue' => 'notifications']))
            ->assertSeeHtml('queue=notifications#queue-notifications-SendOrderNotificationJob');

        $this->travel(4)->minutes();
        $page->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.diagnosis.collector_stale.reason'))
            ->assertSee(__('platform_monitoring.states.stale'))
            ->assertDontSee($workerReason);

        $store->observe($job, 'healthy', immediate: true);
        $page->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.diagnosis.resolved.reason'))
            ->assertDontSee(__('platform_monitoring.diagnosis.collector_stale.reason'));
    }

    public function test_abnormal_queue_filter_and_alert_details_keep_the_exact_job_context(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($admin);
        $store = app(MonitorStore::class);
        $key = 'queue:low:SyncSiteProductsJob';
        $store->observe($key, 'critical', [
            'count' => 8, 'seconds' => 16100, 'stage' => 'retry',
            'wait_seconds' => 16100, 'run_seconds' => 37,
        ], immediate: true);
        $store->observe('queue:low:SyncOrderTrackingJob', 'healthy');
        $store->observe('queue:low:ProcessLogisticsImportJob', 'warning', ['waiting' => 987654], at: now()->subMinutes(5));
        $store->observe('worker:low', 'critical', immediate: true);
        $alert = PlatformMonitorAlert::query()->where('key', $key)->sole();
        $store->claim($alert->id, $admin);

        Livewire::withQueryParams(['tab' => 'queues', 'queue' => 'low'])->test(PlatformMonitoring::class)
            ->assertSeeInOrder([__('platform_monitoring.queue_wait'), __('platform_monitoring.queue_run')])
            ->assertSeeInOrder([
                __('platform_monitoring.hours_minutes', ['hours' => 4, 'minutes' => 28]),
                __('platform_monitoring.seconds', ['value' => 37]),
            ])
            ->assertSeeHtml('id="queue-low-SyncOrderTrackingJob"')
            ->assertDontSeeHtml('id="queue-notifications-SendOrderNotificationJob"')
            ->set('queueFilter', 'abnormal')
            ->assertSeeHtml('id="queue-low-SyncSiteProductsJob"')
            ->assertDontSeeHtml('id="queue-low-SyncOrderTrackingJob"')
            ->assertSee(__('platform_monitoring.queue_abnormal_count', ['count' => 1]))
            ->assertSee(__('platform_monitoring.queue_unavailable_count', ['count' => 4]))
            ->set('queueFilter', 'unavailable')
            ->assertSeeHtml('id="queue-low-ProcessLogisticsImportJob"')
            ->assertSee(__('platform_monitoring.states.stale'))
            ->assertDontSee('987654')
            ->assertDontSeeHtml('id="queue-low-SyncSiteProductsJob"')
            ->set('queueName', null)
            ->assertSeeHtml('id="queue-notifications-SendOrderNotificationJob"');

        Livewire::withQueryParams(['tab' => 'alerts', 'state' => 'all', 'monitor' => $key])
            ->test(PlatformMonitoring::class)
            ->assertSet('status', 'all')
            ->assertSee(__('platform_monitoring.monitor_filter', ['name' => __('platform_monitoring.jobs.SyncSiteProductsJob').' · low']))
            ->assertDontSee(__('platform_monitoring.worker', ['queue' => 'low']))
            ->set('status', 'assigned')
            ->call('openAlert', $alert->id)
            ->assertSee(__('platform_monitoring.hours_minutes', ['hours' => 4, 'minutes' => 28]))
            ->assertSeeHtml('queue=low#queue-low-SyncSiteProductsJob')
            ->call('closeAlert')
            ->assertSet('monitor', $key)
            ->assertSet('status', 'assigned')
            ->set('monitor', '')
            ->set('status', 'all')
            ->assertSee(__('platform_monitoring.worker', ['queue' => 'low']));
    }

    public function test_alert_shortcuts_refresh_results_and_reset_filters(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($admin);
        $store = app(MonitorStore::class);
        $store->observe('accounting', 'critical', immediate: true);
        $store->observe('settlement', 'critical', immediate: true);
        $store->claim(PlatformMonitorAlert::query()->where('key', 'settlement')->sole()->id, $admin);

        $page = Livewire::test(PlatformMonitoring::class)->call('selectTab', 'alerts')
            ->set('status', 'open')
            ->assertSee(__('platform_monitoring.monitors.accounting'))
            ->assertDontSee(__('platform_monitoring.monitors.settlement'))
            ->assertSee(__('platform_monitoring.result_count', ['count' => 1]));

        $store->observe('fund-freeze', 'critical', immediate: true);
        $page->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.monitors.fund-freeze'))
            ->assertSet('status', 'open')
            ->assertSee(__('platform_monitoring.result_count', ['count' => 2]))
            ->set('severity', 'warning')
            ->set('query', 'fund-freeze')
            ->set('monitor', 'fund-freeze')
            ->set('unreadOnly', true)
            ->call('gotoPage', 2)
            ->call('resetAlertFilters')
            ->assertSet('tab', 'alerts')
            ->assertSet('status', 'active')
            ->assertSet('severity', null)
            ->assertSet('query', '')
            ->assertSet('monitor', '')
            ->assertSet('unreadOnly', false)
            ->assertSet('paginators.page', 1)
            ->assertSee(__('platform_monitoring.result_count', ['count' => 3]));
    }

    public function test_notification_filters_apply_immediately_and_work_together(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($admin);
        $store = app(MonitorStore::class);
        $store->observe('accounting', 'critical', immediate: true);
        $store->observe('settlement', 'critical', immediate: true);
        $store->observe('fund-freeze', 'warning', immediate: true);
        $store->markRead($admin, PlatformMonitorAlert::query()->where('key', 'settlement')->sole());
        $store->observe('reserve', 'warning', immediate: true);
        $store->observe('reserve', 'healthy', immediate: true);

        $page = Livewire::test(PlatformMonitoring::class)->call('selectTab', 'alerts')
            ->assertSee(__('platform_monitoring.result_count', ['count' => 3]))
            ->set('unreadOnly', true)
            ->assertDontSee(__('platform_monitoring.monitors.settlement'))
            ->assertSee(__('platform_monitoring.result_count', ['count' => 2]))
            ->set('severity', 'critical')
            ->assertSee(__('platform_monitoring.monitors.accounting'))
            ->assertDontSee(__('platform_monitoring.monitors.fund-freeze'))
            ->assertSee(__('platform_monitoring.result_count', ['count' => 1]))
            ->set('unreadOnly', false)
            ->assertSee(__('platform_monitoring.monitors.settlement'))
            ->assertSee(__('platform_monitoring.result_count', ['count' => 2]));

        $this->assertSame(3, $page->viewData('activeAlertCount'));
        $this->assertSame(0, $page->viewData('businessTodoCount'));
        $page->call('selectTab', 'business');
        $this->assertSame(3, $page->viewData('activeAlertCount'));
    }

    public function test_delivery_shows_safe_failure_reason_and_clears_it_after_successful_retry(): void
    {
        Http::fake(['api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false, 'description' => 'raw Telegram response'], 400)
            ->push(['ok' => true], 200)]);
        Http::preventStrayRequests();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $group = TelegramBot::create([
            'user_id' => auth()->id(), 'bot_token' => '123456:existing_group_bot', 'chat_id' => '-1001234567890',
            'chat_type' => 'supergroup', 'is_enabled' => true,
        ]);
        SystemConfig::set(PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING, $group->id.':'.$group->chat_id);

        $store = app(MonitorStore::class);
        $store->observe('accounting', 'critical', ['count' => 2], immediate: true);
        app(OpsDelivery::class)->deliver();
        $this->assertDatabaseHas('platform_monitor_deliveries', ['event' => 'critical', 'attempts' => 1, 'failure_reason' => 'rejected']);
        $store->observe('accounting', 'healthy', immediate: true);
        $alert = PlatformMonitorAlert::query()->sole();
        $detail = Livewire::test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->assertSeeHtml('href="#platform-monitor-alert-delivery"')
            ->assertSee(__('platform_monitoring.delivery_waiting_retry'))
            ->assertSee(__('platform_monitoring.delivery_errors.rejected'))
            ->assertSee(__('platform_monitoring.delivery_retries', ['count' => 0]))
            ->assertSee(__('platform_monitoring.next_retry'))
            ->assertDontSee('raw Telegram response');
        Livewire::test(PlatformMonitoring::class)->call('selectTab', 'delivery')
            ->assertSee(__('platform_monitoring.states.resolved'))
            ->assertSee(__('platform_monitoring.delivery_errors.rejected'))
            ->assertSee(__('platform_monitoring.next_retry'))
            ->assertDontSee('raw Telegram response');

        $this->travel(2)->minutes();
        app(OpsDelivery::class)->deliver();
        $this->assertDatabaseHas('platform_monitor_deliveries', ['event' => 'critical', 'attempts' => 2, 'failure_reason' => null]);
        $detail->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.sent'))
            ->assertSee(__('platform_monitoring.delivery_retries', ['count' => 1]))
            ->assertDontSee(__('platform_monitoring.delivery_errors.rejected'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/bot123456:existing_group_bot/sendMessage')
            && $request['chat_id'] === $group->chat_id);
        Livewire::test(PlatformMonitoring::class)->call('selectTab', 'delivery')
            ->assertSee(__('platform_monitoring.sent'))
            ->assertSee(__('platform_monitoring.delivery_retries', ['count' => 1]))
            ->assertDontSee(__('platform_monitoring.delivery_errors.rejected'));
    }

    public function test_failed_delivery_filter_reaches_old_rows_and_resets_its_own_page(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $store = app(MonitorStore::class);
        $store->observe('backup', 'critical', immediate: true);
        $oldFailure = PlatformMonitorAlert::query()->where('key', 'backup')->sole();
        DB::table('platform_monitor_deliveries')->insert([
            'alert_id' => $oldFailure->id, 'event' => 'critical', 'snapshot' => '{}', 'available_at' => now(),
            'attempts' => OpsDelivery::MAX_ATTEMPTS, 'failure_reason' => 'connection',
        ]);
        for ($i = 0; $i < 21; $i++) {
            $store->observe('accounting', 'critical', immediate: true);
            $alert = PlatformMonitorAlert::query()->where('key', 'accounting')->whereNull('resolved_at')->sole();
            $store->observe('accounting', 'healthy', immediate: true);
            DB::table('platform_monitor_deliveries')->insert([
                'alert_id' => $alert->id, 'event' => 'critical', 'snapshot' => '{}', 'available_at' => now(),
                'attempts' => $i === 0 ? OpsDelivery::MAX_ATTEMPTS : 1,
                'sent_at' => $i === 1 ? null : now(),
            ]);
        }

        Livewire::test(PlatformMonitoring::class)->call('selectTab', 'delivery')
            ->assertDontSee(__('platform_monitoring.monitors.backup'))
            ->call('gotoPage', 2, 'deliveryPage')
            ->assertSet('paginators.deliveryPage', 2)
            ->assertSee(__('platform_monitoring.monitors.backup'))
            ->set('deliveryFailedOnly', true)
            ->assertSet('paginators.deliveryPage', 1)
            ->assertSee(__('platform_monitoring.delivery_errors.connection'))
            ->assertDontSee(__('platform_monitoring.monitors.accounting'));
    }

    public function test_business_links_open_the_corresponding_filtered_lists(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));

        $response = $this->get(PlatformMonitoring::getUrl(['tab' => 'business']))->assertOk();

        foreach ([
            OrderDisputeEventResource::getUrl('index', ['filters' => ['unread_replies' => ['isActive' => 1]]]),
            ChargebackAlertResource::getUrl('index', ['filters' => ['unlinked' => ['isActive' => 1]]]),
            OrderResource::getUrl('index', ['filters' => ['status' => ['values' => [Order::STATUS_CRYPTO_REVIEW]]]]),
        ] as $url) {
            $response->assertSeeHtml('href="'.e($url).'"');
            $this->get($url)->assertOk();
        }
    }

    public function test_alerts_are_deduplicated_and_claimed_with_independent_read_states(): void
    {
        $this->configureOperationsTelegram();
        config()->set(['platform-monitoring.telegram_token' => 'legacy:token', 'platform-monitoring.telegram_chat' => '-100321']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();
        $first = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $second = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $store = app(MonitorStore::class);
        $key = 'queue:notifications:SendOrderNotificationJob';
        $store->observe($key, 'warning', ['seconds' => 360]);
        $this->assertDatabaseCount('platform_monitor_alerts', 0);
        $this->travel(1)->minute();
        $store->observe($key, 'warning', ['seconds' => 420]);
        $alert = PlatformMonitorAlert::query()->sole();
        $store->markRead($first, $alert);
        $this->assertSame(0, $store->unread($first)->count());
        $this->assertSame(1, $store->unread($second)->count());
        $store->claim($alert->id, $first);
        $store->claim($alert->id, $second);
        $this->assertSame($first->id, $alert->fresh()->assignee_id);
        $this->travel(10)->minutes();
        $store->observe($key, 'critical', ['seconds' => 1020, 'count' => 4, 'stage' => 'retry']);
        $this->assertSame(1, $store->unread($first)->count());
        $this->travel(1)->minute();
        $store->observe($key, 'critical', ['seconds' => 1080, 'count' => 6]);
        $this->assertDatabaseCount('platform_monitor_alerts', 1);
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);
        $this->travel(1)->minute();
        $store->observe($key, 'unknown');
        $this->assertNull($alert->fresh()->resolved_at);
        $this->travel(1)->minute();
        $store->observe($key, 'healthy', ['count' => 0]);
        $this->assertNull($alert->fresh()->resolved_at);
        $this->travel(1)->minute();
        $store->observe($key, 'healthy', ['count' => 0]);
        $this->assertSame('resolved', $alert->fresh()->status);
        app(OpsDelivery::class)->deliver();
        app(OpsDelivery::class)->deliver();
        $this->assertSame(2, DB::table('platform_monitor_deliveries')->whereNotNull('sent_at')->count());
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/bot123456:test_token/sendMessage'
            && $request['chat_id'] === '-100123');
        $this->travelBack();
    }

    public function test_new_critical_alerts_are_visible_from_the_super_admin_bell(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($admin);
        $bell = Livewire::test(PlatformMonitorBell::class)->assertSet('seenCritical', [])
            ->assertSeeHtml('data-pending="false"');
        app(MonitorStore::class)->observe('external:website', 'critical', external: true);
        $alert = PlatformMonitorAlert::query()->sole();

        $bell->call('refreshAlerts')->assertSet('seenCritical', [$alert->id])
            ->assertSee(__('platform_monitoring.monitors.website'))
            ->assertSeeHtml('data-pending="true"')
            ->assertSeeHtml('data-unread="true"')
            ->assertSeeHtml('fi-icon-btn-badge-ctn');
        Livewire::withQueryParams(['tab' => 'alerts', 'alert' => $alert->id])->test(PlatformMonitoring::class)
            ->assertSee(__('platform_monitoring.system_alerts'))
            ->assertSet('selectedAlert', $alert->id)
            ->assertSeeHtml('class="platform-monitor-drawer"')
            ->call('closeAlert')->assertSet('selectedAlert', null)->assertOk();
        $this->assertSame(0, app(MonitorStore::class)->unread($admin)->count());
        $bell->call('refreshAlerts')->assertSeeHtml('data-pending="true"')
            ->assertSee(__('platform_monitoring.monitors.website'))
            ->assertDontSeeHtml('data-unread="true"')
            ->assertDontSeeHtml('fi-icon-btn-badge-ctn');

        app(MonitorStore::class)->observe('external:website', 'healthy', immediate: true, external: true);
        $bell->call('refreshAlerts')->assertSeeHtml('data-pending="false"')
            ->assertSee(__('platform_monitoring.states.resolved'))
            ->assertSeeHtml('data-unread="true"');
    }

    public function test_openai_diagnosis_only_runs_on_request_and_stores_validated_evidence(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $key = 'sk-proj-fictional-monitor-key';
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::OPENAI_API_KEY)
            ->firstOrFail()->update(['secret_value' => $key]);
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response($this->aiResponse())]);
        $store = app(MonitorStore::class);
        $store->observe('queue:notifications:SendOrderNotificationJob', 'critical', [
            'count' => 33, 'stage' => 'waiting', 'order_no' => 'PRIVATE-ORDER-404',
            'payload' => ['email' => 'person@example.test', 'token' => 'private-notification-token'],
        ]);
        $alert = PlatformMonitorAlert::query()->sole();

        $page = Livewire::test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->assertSee(__('platform_monitoring.ai.run'))
            ->assertDontSee($key);
        $page->call('refreshMonitoring');
        Http::assertNothingSent();

        $page->call('analyzeAlertWithAi')
            ->assertSee('The queue may be missing a consumer.')
            ->assertSee(__('platform_monitoring.ai.confidence.possible'))
            ->assertDontSee($key);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($key): bool {
            $input = json_decode($request['input'], true, flags: JSON_THROW_ON_ERROR);

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $request->hasHeader('Authorization', 'Bearer '.$key)
                && $request['store'] === false
                && $request['text']['format']['strict'] === true
                && $input['evidence'][0]['count'] === 33
                && ! str_contains($request['input'], $key)
                && ! str_contains($request['input'], 'PRIVATE-ORDER-404')
                && ! str_contains($request['input'], 'person@example.test')
                && ! str_contains($request['input'], 'private-notification-token');
        });
        $this->assertSame(['reading_1'], $alert->fresh()->ai_diagnosis['evidence_ids']);

        Livewire::test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->assertSee('The queue may be missing a consumer.');
        Http::assertSentCount(1);
    }

    public function test_invalid_openai_evidence_and_recovery_during_analysis_do_not_publish_a_result(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::OPENAI_API_KEY)
            ->firstOrFail()->update(['secret_value' => 'sk-proj-fictional-monitor-key']);
        $store = app(MonitorStore::class);
        $store->observe('settlement', 'critical', ['count' => 8]);
        $alert = PlatformMonitorAlert::query()->sole();
        $attempt = 0;
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => function () use ($store, &$attempt) {
            if (++$attempt === 1) {
                return Http::response($this->aiResponse('invented_evidence'));
            }

            $store->observe('settlement', 'healthy', immediate: true);

            return Http::response($this->aiResponse());
        }]);

        $page = Livewire::test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->call('analyzeAlertWithAi')
            ->assertSee(__('platform_monitoring.ai.outcomes.failed'));
        $this->assertNull($alert->fresh()->ai_diagnosis);

        $page->call('analyzeAlertWithAi')
            ->assertSee(__('platform_monitoring.ai.outcomes.alert_changed'))
            ->assertDontSee('The queue may be missing a consumer.');
        $this->assertNull($alert->fresh()->ai_diagnosis);
        $this->assertNotNull($alert->fresh()->resolved_at);
    }

    private function aiResponse(string $evidence = 'reading_1'): array
    {
        return [
            'status' => 'completed',
            'output' => [
                ['type' => 'reasoning', 'summary' => []],
                ['type' => 'message', 'role' => 'assistant', 'content' => [
                    ['type' => 'output_text', 'text' => json_encode([
                        'confidence' => 'possible',
                        'summary' => 'The queue may be missing a consumer.',
                        'next_step' => 'Check the worker subscriptions.',
                        'evidence_ids' => [$evidence],
                    ], JSON_THROW_ON_ERROR)],
                ]],
            ],
        ];
    }

    public function test_healthchecks_token_migration_preserves_the_encrypted_token_when_renaming_the_setting(): void
    {
        $oldKey = 'platform_monitoring.external_token';
        $newKey = PlatformMonitoringSettings::HEALTHCHECKS_TOKEN;
        $migration = require database_path('migrations/2026_12_18_172244_rename_healthchecks_webhook_token_setting.php');
        $migration->down();

        $token = str_repeat('a', 40);
        $record = SystemConfig::query()->where('config_key', $oldKey)->firstOrFail();
        $record->update(['secret_value' => $token]);
        $encrypted = $record->getRawOriginal('secret_value');
        $this->assertSame($token, SystemConfig::secret($oldKey));
        $this->assertNull(PlatformMonitoringSettings::externalToken());

        $migration->up();

        $this->assertSame($newKey, $record->refresh()->config_key);
        $this->assertSame($encrypted, $record->getRawOriginal('secret_value'));
        $this->assertNull(SystemConfig::secret($oldKey));
        $this->assertSame($token, PlatformMonitoringSettings::externalToken());
    }

    public function test_external_events_are_authenticated_and_ignore_out_of_order_delivery(): void
    {
        $this->travelTo(now()->startOfMinute());
        config()->set('app.timezone', 'Asia/Shanghai');
        $token = str_repeat('a', 40);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        config()->set('platform-monitoring.healthchecks_token', str_repeat('z', 40));
        $url = route('platform-monitoring.external', ['monitor' => 'website']);
        $this->withToken(str_repeat('z', 40))->postJson($url)->assertNotFound();
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_TOKEN)->firstOrFail()
            ->update(['secret_value' => $token]);
        $this->withToken(str_repeat('z', 40))->postJson($url)->assertUnauthorized();
        $this->flushHeaders();
        $this->postJson($url, ['status' => 'down', 'observed_at' => now()->utc()->toIso8601String()])->assertUnauthorized();

        $this->withToken($token)->postJson($url, ['status' => 'down', 'observed_at' => now()->utc()->toIso8601String()])->assertNoContent();
        $this->withToken($token)->postJson($url, ['status' => 'up', 'observed_at' => now()->subMinute()->utc()->toIso8601String()])->assertNoContent();
        $this->assertDatabaseHas('platform_monitor_alerts', ['key' => 'external:website', 'status' => 'open']);

        $this->travel(1)->minute();
        $this->withToken($token)->postJson($url, ['status' => 'up', 'observed_at' => now()->utc()->toIso8601String()])->assertNoContent();
        $this->assertDatabaseHas('platform_monitor_alerts', ['key' => 'external:website', 'status' => 'resolved']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 0);
        $this->travelBack();
    }

    public function test_hetrixtools_routes_its_bound_monitors_and_resolves_alerts_without_telegram_delivery(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->configureOperationsTelegram();
        $legacyToken = str_repeat('a', 40);
        $token = str_repeat('b', 40);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::HEALTHCHECKS_TOKEN, $legacyToken);
        SystemConfig::set(PlatformMonitoringSettings::HETRIXTOOLS_TOKEN, $token);
        $hook = route('platform-monitoring.hetrixtools');

        foreach (['website', 'scheduler', 'collector', 'ops-delivery'] as $index => $monitor) {
            $id = str_repeat((string) ($index + 1), 32);
            SystemConfig::set(PlatformMonitoringSettings::EXTERNAL_PROVIDERS[$monitor], json_encode([
                'provider' => 'hetrixtools', 'monitor_id' => $id,
            ], JSON_THROW_ON_ERROR));
            $down = ['monitor_id' => $id, 'monitor_status' => 'offline', 'timestamp' => now()->timestamp];
            $up = [...$down, 'monitor_status' => 'online', 'timestamp' => now()->timestamp + 30];
            $this->withToken($legacyToken)->postJson($hook, $down)->assertUnauthorized();
            $this->withToken($legacyToken)->postJson(route('platform-monitoring.external', ['monitor' => $monitor]), [
                'status' => 'down', 'observed_at' => now()->toIso8601String(),
            ])->assertNotFound();
            $this->withToken($token)->postJson($hook, $down)->assertNoContent();
            $this->postJson($hook, $down)->assertNoContent();
            $this->assertDatabaseHas('platform_monitor_alerts', ['key' => 'external:'.$monitor, 'status' => 'open', 'occurrences' => 1]);
            $this->postJson($hook, $up)->assertNoContent();
            $this->postJson($hook, $down)->assertNoContent();
            $this->assertDatabaseHas('platform_monitor_alerts', ['key' => 'external:'.$monitor, 'status' => 'resolved']);
        }

        $this->assertDatabaseCount('platform_monitor_alerts', 4);
        $this->assertDatabaseCount('platform_monitor_deliveries', 0);
        $this->postJson($hook, [...$down, 'monitor_id' => str_repeat('f', 32)])->assertNotFound();
        $this->postJson($hook, [...$down, 'timestamp' => now()->addMinutes(2)->timestamp])->assertUnprocessable();

        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        $alert = PlatformMonitorAlert::query()->where('key', 'external:website')->sole();
        SystemConfig::set(PlatformMonitoringSettings::EXTERNAL_PROVIDERS['website'], 'healthchecks');
        Livewire::test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->assertSee(__('platform_monitoring.external_delivery_source', ['provider' => 'HetrixTools']))
            ->assertSeeHtml('href="https://hetrixtools.com/dashboard/"')
            ->assertDontSeeHtml('href="https://healthchecks.io/"')
            ->assertDontSee(__('platform_monitoring.sscpay_delivery'));
    }

    #[TestWith(['healthchecks', false])]
    #[TestWith(['healthchecks', true])]
    #[TestWith(['hetrixtools', false])]
    #[TestWith(['hetrixtools', true])]
    public function test_same_second_external_failure_and_recovery_leave_one_resolved_alert(string $provider, bool $recoveryFirst): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->configureOperationsTelegram();
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $token = str_repeat('b', 40);
        $id = str_repeat('a', 32);

        if ($provider === 'hetrixtools') {
            SystemConfig::set(PlatformMonitoringSettings::HETRIXTOOLS_TOKEN, $token);
            SystemConfig::set(PlatformMonitoringSettings::EXTERNAL_PROVIDERS['website'], json_encode([
                'provider' => $provider,
                'monitor_id' => $id,
            ], JSON_THROW_ON_ERROR));
            $url = route('platform-monitoring.hetrixtools');
            $down = ['monitor_id' => $id, 'monitor_status' => 'offline', 'timestamp' => now()->timestamp];
            $up = [...$down, 'monitor_status' => 'online'];
        } else {
            SystemConfig::set(PlatformMonitoringSettings::HEALTHCHECKS_TOKEN, $token);
            $url = route('platform-monitoring.external', ['monitor' => 'website']);
            $down = ['status' => 'down', 'observed_at' => now()->utc()->toIso8601String()];
            $up = [...$down, 'status' => 'up'];
        }

        $this->withToken($token);
        foreach ($recoveryFirst ? [$up, $down, $down, $up] : [$down, $down, $up, $up, $down] as $payload) {
            $this->postJson($url, $payload)->assertNoContent();
        }

        $alert = PlatformMonitorAlert::query()->where('key', 'external:website')->sole();
        $this->assertSame('resolved', $alert->status);
        $this->assertSame(1, $alert->occurrences);
        $this->assertSame(['opened', 'resolved'], array_column($alert->history, 'event'));
        $this->assertSame($alert->history[0]['at'], $alert->history[1]['at']);
        $this->assertDatabaseHas('platform_monitor_readings', ['key' => 'external:website', 'status' => 'healthy']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 0);
    }

    public function test_heartbeats_use_each_selected_provider_and_do_not_send_a_mismatched_url(): void
    {
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $scheduler = 'https://sm.hetrixtools.net/hb/?s=scheduler';
        $collector = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        $delivery = 'https://sm.hetrixtools.net/hb/?s=delivery';
        SystemConfig::set(PlatformMonitoringSettings::SCHEDULER_PING_URL, $scheduler);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['collector'], $collector);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['ops-delivery'], $delivery);
        foreach (['scheduler', 'ops-delivery'] as $monitor) {
            SystemConfig::set(PlatformMonitoringSettings::EXTERNAL_PROVIDERS[$monitor], '{"provider":"hetrixtools"}');
        }
        Http::preventStrayRequests()->fake([
            'https://sm.hetrixtools.net/hb/*' => Http::response('', 204),
            $collector => Http::response('OK'),
        ]);

        $transport = app(MonitorTransport::class);
        $transport->scheduler();
        $transport->pipelineCompleted('collector');
        $transport->pipelineCompleted('ops-delivery');
        SystemConfig::set(PlatformMonitoringSettings::EXTERNAL_PROVIDERS['collector'], '{"provider":"hetrixtools"}');
        $transport->pipelineCompleted('collector');

        Http::assertSent(fn ($request): bool => $request->url() === $scheduler && $request->method() === 'HEAD');
        Http::assertSent(fn ($request): bool => $request->url() === $collector && $request->method() === 'POST');
        Http::assertSent(fn ($request): bool => $request->url() === $delivery && $request->method() === 'HEAD');
        Http::assertSentCount(3);
        $this->assertDatabaseHas('platform_monitor_readings', ['key' => 'scheduler', 'status' => 'healthy']);
        $this->assertStringNotContainsString($scheduler, DB::table('platform_monitor_readings')->where('key', 'scheduler')->value('details'));
    }

    public function test_database_queue_distinguishes_ready_running_and_retrying_tasks(): void
    {
        config()->set(['queue.default' => 'database', 'queue.connections.database.retry_after' => 120]);
        $this->createJobsTable();
        $now = now()->timestamp;
        foreach ([
            [0, null, $now - 400],
            [1, $now - 10, $now - 20],
            [1, $now - 200, $now - 300],
            [0, null, $now + 600],
        ] as $index => [$attempts, $reserved, $available]) {
            DB::table('jobs')->insert([
                'queue' => 'notifications',
                'payload' => json_encode(['uuid' => 'job-'.$index, 'displayName' => 'App\\Jobs\\SendOrderNotificationJob']),
                'attempts' => $attempts, 'reserved_at' => $reserved, 'available_at' => $available, 'created_at' => $now - 900,
            ]);
        }

        app(QueueReadings::class)->collect();

        $store = app(MonitorStore::class);
        $snapshot = $store->readings()->get('queue:notifications:SendOrderNotificationJob');
        $this->assertSame('warning', $snapshot->status);
        $this->assertSame(3, $snapshot->details['count']);
        $this->assertSame(1, $snapshot->details['waiting']);
        $this->assertSame(1, $snapshot->details['running']);
        $this->assertSame(1, $snapshot->details['retry']);
        $this->assertGreaterThanOrEqual(400, $snapshot->details['seconds']);
        $this->assertSame(4, DB::table('jobs')->where('payload', 'like', '%PlatformQueueProbe%')->count());
    }

    public function test_external_pipeline_heartbeats_create_and_resolve_alerts_without_using_the_local_outbox(): void
    {
        $this->freezeTime();
        $token = str_repeat('a', 40);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_TOKEN)->firstOrFail()
            ->update(['secret_value' => $token]);

        foreach (['collector', 'ops-delivery'] as $monitor) {
            $url = route('platform-monitoring.external', ['monitor' => $monitor]);
            $this->withToken($token)->postJson($url, ['status' => 'down', 'observed_at' => now()->toIso8601String()])->assertNoContent();
            $this->assertDatabaseHas('platform_monitor_alerts', ['key' => 'external:'.$monitor, 'status' => 'open']);
            $this->travel(1)->minute();
            $this->withToken($token)->postJson($url, ['status' => 'up', 'observed_at' => now()->toIso8601String()])->assertNoContent();
            $this->assertDatabaseHas('platform_monitor_alerts', ['key' => 'external:'.$monitor, 'status' => 'resolved']);
        }

        $this->assertDatabaseCount('platform_monitor_deliveries', 0);
    }

    public function test_payment_discrepancy_monitoring_defaults_to_paused_during_an_order_query(): void
    {
        $this->createMerchantAndApplication();
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, '1');
        $method = $this->makePaymentMethod('stripe');
        $order = $this->makeOrder('MISMATCH-PAUSED', 'SHOP-PAUSED', [
            'status' => 'paid', 'paid_at' => now()->subHour(),
            'gateway_status' => 'paid', 'gateway_status_updated_at' => now()->subHour(),
            'payment_method' => $method->method_code, 'payment_method_id' => $method->id,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://shop.example.com/wp-json/payment-plugin/v1/order-query*' => Http::response([
                'code' => 0, 'data' => ['status' => 'failed', 'updated_at' => now()->utc()->toIso8601String()],
            ]),
        ]);

        app(OrderPaymentStatusService::class)->queryAndApply($order);
        app(PaymentStatusDiscrepancies::class)->collect();

        Http::assertSentCount(1);
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertDatabaseHas('order_gateway_status_events', ['order_id' => $order->id, 'status' => 'failed', 'monitor_pending' => false]);
        $this->assertDatabaseMissing('platform_monitor_readings', ['key' => PaymentStatusDiscrepancies::KEY]);
        $this->assertDatabaseEmpty('platform_monitor_alerts');
    }

    public function test_confirmed_payment_discrepancies_are_grouped_and_rechecks_send_one_recovery(): void
    {
        config(['platform-monitoring.payment_discrepancies_enabled' => true]);
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->signInForOrderImpact();
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, '1');
        $this->configureOperationsTelegram();
        $method = $this->makePaymentMethod('stripe');
        $attributes = [
            'status' => 'paid', 'paid_at' => now()->subHour(),
            'gateway_status' => 'paid', 'gateway_status_updated_at' => now()->subHour(),
            'payment_method' => $method->method_code, 'payment_method_id' => $method->id,
        ];
        $first = $this->makeOrder('MISMATCH-01', 'SHOP-MISMATCH-01', $attributes);
        $second = $this->makeOrder('MISMATCH-02', 'SHOP-MISMATCH-02', $attributes);
        $confirmed = fn (string $status, $at): array => ['code' => 0, 'data' => ['status' => $status, 'updated_at' => $at->utc()->toIso8601String()]];
        Http::preventStrayRequests();
        Http::fake([
            'https://shop.example.com/wp-json/payment-plugin/v1/order-query*' => Http::sequence()
                ->push($confirmed('paid', now()))
                ->push($confirmed('failed', now()->subHours(2)))
                ->push($confirmed('failed', now()))
                ->push($confirmed('cancelled', now()))
                ->push($confirmed('failed', now()))
                ->push($confirmed('paid', now()->addMinutes(5)))
                ->push(['code' => 0, 'data' => ['status' => 'unrecognized']])
                ->push($confirmed('paid', now()->addMinutes(20))),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        $payments = app(OrderPaymentStatusService::class);
        $monitor = app(PaymentStatusDiscrepancies::class);

        $payments->handle(['s_order_id' => $first->order_no, 'status' => 'failed', 'updated_at' => now()->toIso8601String()]);
        $payments->queryAndApply($first);
        $monitor->collect();
        $this->assertDatabaseCount('platform_monitor_alerts', 0);

        $payments->queryAndApply($first);
        $payments->queryAndApply($second);
        $payments->queryAndApply($first);
        $monitor->collect();
        $alert = PlatformMonitorAlert::query()->sole();
        $this->assertSame(2, $alert->details['count']);
        $this->assertDatabaseCount('platform_payment_discrepancies', 2);
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);
        $this->assertSame('paid', $first->refresh()->status);

        config(['platform-monitoring.payment_discrepancies_enabled' => false]);
        $beforePause = now();
        $this->travelTo($beforePause->copy()->addMinutes(5));
        $monitor->recheckDue($payments);
        $monitor->collect();
        app(OpsDelivery::class)->deliver();
        $this->assertSame(0, (int) DB::table('platform_payment_discrepancies')->sum('rechecks'));
        $this->assertDatabaseHas('platform_monitor_deliveries', ['alert_id' => $alert->id, 'attempts' => 0, 'sent_at' => null]);
        $this->assertFalse(MonitorStore::enabledAlerts()->whereKey($alert->id)->exists());
        $store = app(MonitorStore::class);
        $this->assertFalse($store->unread(auth()->user())->whereKey($alert->id)->exists());
        $this->assertSame(0, $store->listing(auth()->user(), 'active', '', false, '')->total());
        $this->assertSame(1, $store->listing(auth()->user(), 'all', '', false, '', PaymentStatusDiscrepancies::KEY)->total());
        $this->assertDatabaseHas('platform_monitor_alerts', ['id' => $alert->id, 'resolved_at' => null]);
        $this->assertNotContains(PaymentStatusDiscrepancies::KEY, MonitorCatalog::overviewGroups()['business']);
        $this->travelTo($beforePause);
        config(['platform-monitoring.payment_discrepancies_enabled' => true]);

        $dashboard = Livewire::withQueryParams(['tab' => 'alerts', 'monitor' => PaymentStatusDiscrepancies::KEY])
            ->test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->assertSee(__('platform_monitoring.payment_discrepancy.platform_status'))
            ->assertSee(__('admin.order.statuses.paid'))
            ->assertSee(__('admin.order.statuses.failed'))
            ->assertSee('SHOP-MISMATCH-01')
            ->assertSeeHtml('href="'.e(LogViewer::getUrl(['order' => $first->order_no])).'"');

        app(OpsDelivery::class)->deliver();
        $this->travel(5)->minutes();
        $monitor->recheckDue($payments);
        $monitor->collect();
        $this->assertSame(1, $alert->refresh()->details['count']);
        $this->assertNull($alert->resolved_at);
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);

        $this->travel(15)->minutes();
        $monitor->recheckDue($payments);
        $monitor->collect();
        $monitor->collect();
        $this->assertNotNull($alert->refresh()->resolved_at);
        $this->assertDatabaseCount('platform_monitor_deliveries', 2);
        $dashboard->call('refreshMonitoring')->assertSee(__('platform_monitoring.states.resolved'));
        app(OpsDelivery::class)->deliver();
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.telegram.org')
            && str_contains($request['text'], __('platform_monitoring.states.resolved'))
            && str_contains($request['text'], 'query='.$alert->id)
            && ! str_contains($request['text'], $first->order_no));
        $this->assertSame(2, DB::table('platform_monitor_deliveries')->whereNotNull('sent_at')->count());
    }

    public function test_alert_log_link_prefers_task_matches_and_falls_back_to_the_alert_time_window(): void
    {
        $this->signInForOrderImpact();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $store = app(MonitorStore::class);
        $store->observe('queue:notifications:SendOrderNotificationJob', 'critical', immediate: true);
        $store->observe('external:scheduler', 'critical', immediate: true, external: true);
        $taskAlert = PlatformMonitorAlert::query()->where('key', 'queue:notifications:SendOrderNotificationJob')->sole();
        $externalAlert = PlatformMonitorAlert::query()->where('key', 'external:scheduler')->sole();

        $row = fn (string $date, string $message, ?array $context = null): array => [
            'date' => $date, 'env' => 'testing', 'log_level' => LogLevel::ERROR, 'message' => $message,
            'description' => null, 'mail' => null, 'context' => $context, 'raw_stack' => '', 'has_stack' => false, 'file' => 'test.log',
        ];
        $provider = $this->mock(LogProvider::class);
        $provider->shouldReceive('getRows')->andReturn([
            $row(now()->toDateTimeString(), 'Matched callback failure', ['job' => 'App\\Jobs\\SendOrderNotificationJob']),
            $row(now()->subMinute()->toDateTimeString(), 'Nearby unrelated entry'),
            $row(now()->subMinutes(16)->toDateTimeString(), 'SendOrderNotificationJob outside window'),
        ]);
        $provider->shouldReceive('getCount')->andReturn(3);
        $provider->shouldReceive('getFilesForFilter')->andReturn([]);

        Livewire::withQueryParams(['alert' => (string) $taskAlert->id])->test(LogViewer::class)
            ->assertSee('Matched callback failure')
            ->assertDontSee('Nearby unrelated entry')
            ->assertDontSee('SendOrderNotificationJob outside window');

        Livewire::withQueryParams(['alert' => (string) $externalAlert->id])->test(LogViewer::class)
            ->assertSee(__('admin.log_viewer.correlated_external'))
            ->assertSee('Nearby unrelated entry')
            ->assertDontSee('SendOrderNotificationJob outside window');
    }

    public function test_callback_impact_links_queued_attempts_and_counts_distinct_orders(): void
    {
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->signInForOrderImpact();
        config()->set(['queue.default' => 'database', 'queue.connections.database.retry_after' => 120]);
        $this->createJobsTable();
        $order = $this->makeOrder('IMPACT-CALLBACK-1', 'MERCHANT-CALLBACK-1', ['notify_url' => 'https://example.test/private-notify']);
        $pending = OrderNotificationAttempt::createInitialAttempt($order, 'trade_result', []);
        $running = OrderNotificationAttempt::createInitialAttempt($order, 'refund_result', []);
        $running->update(['status' => 'processing']);
        $queue = Queue::connection();
        $queue->push(new SendOrderNotificationJob($pending->id), '', 'notifications');
        $queue->push(new SendOrderNotificationJob($pending->id), '', 'notifications');
        $runningJob = $queue->push(new SendOrderNotificationJob($running->id), '', 'notifications');
        DB::table('jobs')->where('id', $runningJob)->update(['attempts' => 1, 'reserved_at' => now()->timestamp]);
        $unknownJob = $queue->push(new SendOrderNotificationJob($pending->id), '', 'notifications');
        $payload = json_decode(DB::table('jobs')->where('id', $unknownJob)->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $payload['data']['command'] = 'unexpected payload';
        DB::table('jobs')->where('id', $unknownJob)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        app(MonitorStore::class)->observe('queue:notifications:SendOrderNotificationJob', 'critical');
        $alert = PlatformMonitorAlert::query()->sole();
        app(MonitorStore::class)->claim($alert->id, auth()->user());

        $this->get(PlatformMonitoring::getUrl(['tab' => 'alerts', 'alert' => $alert->id]))->assertOk()
            ->assertSeeInOrder([
                __('platform_monitoring.assignee'),
                auth()->user()->name,
                __('platform_monitoring.affected'),
                __('platform_monitoring.impact.distinct_orders', ['count' => 1]),
                __('platform_monitoring.latest_evidence'),
            ])
            ->assertSeeHtml('href="#platform-monitor-affected-orders"')
            ->assertSeeHtml('id="platform-monitor-affected-orders"')
            ->assertSeeHtml('queue=notifications#queue-notifications-SendOrderNotificationJob')
            ->assertSee(__('platform_monitoring.impact.tasks', ['count' => 4]))
            ->assertSee(__('platform_monitoring.impact.distinct_orders', ['count' => 1]))
            ->assertSee('IMPACT-CALLBACK-1')
            ->assertSee('MERCHANT-CALLBACK-1')
            ->assertSeeHtml('href="'.e(LogViewer::getUrl(['alert' => $alert->id])).'"')
            ->assertSeeHtml('href="'.e(LogViewer::getUrl(['order' => 'IMPACT-CALLBACK-1'])).'"')
            ->assertSee(__('platform_monitoring.impact.steps.callback_waiting'))
            ->assertSee(__('platform_monitoring.impact.steps.callback_sending'))
            ->assertSee(__('platform_monitoring.impact.no_order'))
            ->assertDontSee('private-notify');
    }

    public function test_accounting_impact_shares_backlog_filters_and_keeps_totals_across_pages(): void
    {
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->signInForOrderImpact();
        for ($i = 1; $i <= 16; $i++) {
            $order = $this->makeOrder("IMPACT-ACCOUNT-$i", "MERCHANT-ACCOUNT-$i");
            OrderAccountingTask::create([
                'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'type' => OrderAccountingTask::TYPE_PAID,
                'status' => OrderAccountingTask::STATUS_PENDING,
                'last_error' => $i === 1 ? 'Recorded failure' : null,
                'next_attempt_at' => $i === 1 ? now()->addMinute() : null,
            ]);
        }
        $excluded = $this->makeOrder('EXCLUDED-REFUND', 'EXCLUDED-ORDER-REFUND');
        OrderAccountingTask::create([
            'merchant_id' => $excluded->merchant_id, 'order_id' => $excluded->id, 'type' => OrderAccountingTask::TYPE_REFUND,
            'status' => OrderAccountingTask::STATUS_PENDING, 'last_error' => OrderAccountingTask::REFUND_DETAIL_REQUIRED,
        ]);
        app(MonitorStore::class)->observe('accounting', 'critical');
        $alert = PlatformMonitorAlert::query()->sole();

        Livewire::test(PlatformMonitoring::class)->call('openAlert', $alert->id)
            ->assertSee(__('platform_monitoring.impact.tasks', ['count' => 16]))
            ->assertSee(__('platform_monitoring.impact.distinct_orders', ['count' => 16]))
            ->assertSee(__('platform_monitoring.impact.steps.accounting_retry_scheduled'))
            ->assertDontSee('MERCHANT-ACCOUNT-16')
            ->call('selectImpactPage', 2)
            ->assertSee('MERCHANT-ACCOUNT-16')
            ->assertDontSee('EXCLUDED-ORDER-REFUND')
            ->assertSee(__('platform_monitoring.impact.tasks', ['count' => 16]));
    }

    public function test_finance_impact_excludes_ineligible_records_and_keeps_reserves_without_orders(): void
    {
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->signInForOrderImpact();
        $paid = $this->makeOrder('IMPACT-FINANCE-1', 'MERCHANT-FINANCE-1', ['status' => 'paid']);
        $disputed = $this->makeOrder('IMPACT-DISPUTED-2', 'EXCLUDED-DISPUTED', ['status' => 'paid', 'gateway_status' => 'disputing']);
        foreach ([$paid, $disputed] as $order) {
            OrderSettlement::create([
                'merchant_id' => $order->merchant_id, 'order_id' => $order->id,
                'amount' => '90.00', 'remaining_amount' => '90.00', 'reserve_amount' => '0.00', 'available_amount' => '0.00',
                'mode' => 'immediate', 'cycle_days' => 7, 'reserve_percent' => '10.0000', 'reserve_days' => 30,
                'status' => 'pending', 'started_at' => now()->subDay(), 'due_at' => now()->subHour(),
            ]);
        }
        foreach ([$paid->id, $disputed->id, null] as $orderId) {
            MerchantFundFreeze::create([
                'merchant_id' => $paid->merchant_id, 'order_id' => $orderId,
                'amount' => '10.00', 'status' => 'frozen', 'reason' => 'fixture',
                'frozen_at' => now()->subDay(), 'release_at' => now()->subHour(),
            ]);
        }
        $store = app(MonitorStore::class);
        $store->observe('settlement', 'critical');
        $store->observe('fund-freeze', 'critical');
        $settlement = PlatformMonitorAlert::query()->where('key', 'settlement')->sole();
        $freeze = PlatformMonitorAlert::query()->where('key', 'fund-freeze')->sole();

        $page = Livewire::test(PlatformMonitoring::class)->call('openAlert', $settlement->id)
            ->assertSee(__('platform_monitoring.impact.tasks', ['count' => 1]))
            ->assertSee(__('platform_monitoring.impact.steps.settlement'))
            ->assertSee('MERCHANT-FINANCE-1')
            ->assertDontSee('EXCLUDED-DISPUTED')
            ->call('openAlert', $freeze->id)
            ->assertSee(__('platform_monitoring.impact.tasks', ['count' => 2]))
            ->assertSee(__('platform_monitoring.impact.distinct_orders', ['count' => 1]))
            ->assertSee(__('platform_monitoring.impact.steps.fund-freeze'))
            ->assertSee(__('platform_monitoring.impact.no_order'))
            ->assertDontSee('EXCLUDED-DISPUTED');

        $store->observe('fund-freeze', 'healthy', immediate: true);
        $page->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.impact.resolved'))
            ->assertDontSee('MERCHANT-FINANCE-1');
    }

    private function signInForOrderImpact(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
    }

    private function createJobsTable(): void
    {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->text('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public function test_empty_business_collectors_produce_health_states(): void
    {
        foreach (['verification_enabled', 'history_enabled', 'settlement_enabled'] as $setting) {
            SystemConfig::set('crypto.'.$setting, true);
        }
        app(BusinessReadings::class)->collect();

        $readings = app(MonitorStore::class)->readings();
        foreach (['accounting', 'settlement', 'fund-freeze', 'manual-accounting', 'crypto-verify', 'crypto-settlement'] as $key) {
            $this->assertSame('healthy', $readings->get($key)->status);
            $this->assertSame(0, $readings->get($key)->details['count']);
        }
    }

    public function test_exchange_fetch_alerts_immediately_and_recovers_after_an_actual_write(): void
    {
        $this->travelTo(now()->startOfMinute());
        SystemConfig::set('exchange.supported_currencies', ['USD', 'EUR', 'JPY']);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $this->configureOperationsTelegram();
        config()->set([
            'services.exchange_rate.url' => 'https://rates.test/latest',
            'services.exchange_rate.key' => 'test-key',
        ]);
        Http::fake([
            'rates.test/*' => Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)
                ->push(['rates' => ['USD' => 1]])->push(['rates' => ['EUR' => 0.92]]),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        Http::preventStrayRequests();

        $this->artisan('exchange:fetch')->assertFailed();
        $alert = PlatformMonitorAlert::query()->where('key', ExchangeRateReadings::FETCH)->sole();
        $this->assertSame('critical', $alert->severity);
        $this->assertSame(['EUR', 'JPY'], $alert->details['currency_codes']);

        $this->artisan('exchange:fetch')->assertSuccessful();
        $this->assertDatabaseCount('platform_monitor_alerts', 1);
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);

        Schema::drop('exchange_rate_histories');
        $this->artisan('exchange:fetch')->expectsOutputToContain('Failed to record exchange rate history')->assertSuccessful();
        $this->assertSame('resolved', $alert->fresh()->status);
        $this->assertDatabaseHas('exchange_rates', ['target_currency' => 'EUR', 'base_currency' => 'USD']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 2);
        app(OpsDelivery::class)->deliver();
        app(OpsDelivery::class)->deliver();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org')
            && str_contains($request['text'], __('platform_monitoring.states.resolved'))
            && str_contains($request['text'], 'JPY'));
    }

    public function test_exchange_freshness_escalates_at_the_configured_times_and_resolves_when_all_rates_update(): void
    {
        $this->travelTo(now()->startOfMinute());
        SystemConfig::set('exchange.supported_currencies', ['USD', 'EUR', 'JPY']);
        $this->configureOperationsTelegram();
        ExchangeRate::updateBatchRates(['EUR' => 1.05, 'JPY' => 0.01]);

        $monitor = app(ExchangeRateReadings::class);
        $monitor->collect();
        $this->travel(134)->minutes();
        $monitor->collect();
        $this->assertDatabaseCount('platform_monitor_alerts', 0);
        $this->travel(1)->minute();
        ExchangeRate::updateBatchRates(['EUR' => 1.06]);
        $monitor->collect();
        $alert = PlatformMonitorAlert::query()->where('key', ExchangeRateReadings::FRESHNESS)->sole();
        $this->assertSame('warning', $alert->severity);
        $this->assertSame(['JPY'], $alert->details['currency_codes']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 0);

        $this->travel(119)->minutes();
        $monitor->collect();
        $this->assertSame('warning', $alert->fresh()->severity);
        $this->travel(1)->minute();
        $monitor->collect();
        $this->assertSame('critical', $alert->fresh()->severity);
        $this->assertSame(15300, $alert->fresh()->details['currencies']['JPY']['seconds']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);

        ExchangeRate::updateBatchRates(['JPY' => 0.01]);
        $monitor->collect();
        $this->assertSame('resolved', $alert->fresh()->status);
        $this->assertDatabaseHas('platform_monitor_deliveries', ['alert_id' => $alert->id, 'event' => 'resolved']);
    }

    public function test_exchange_suppresses_duplicate_critical_delivery_during_a_full_outage_and_tracks_new_currencies(): void
    {
        $this->travelTo(now()->startOfMinute());
        SystemConfig::set('exchange.supported_currencies', ['USD', 'EUR', 'JPY']);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $this->configureOperationsTelegram();
        ExchangeRate::updateBatchRates(['EUR' => 1.05, 'JPY' => 0.01]);
        $monitor = app(ExchangeRateReadings::class);
        $monitor->recordResult([]);

        $this->travel(255)->minutes();
        SystemConfig::set('exchange.supported_currencies', ['USD', 'EUR', 'JPY', 'GBP']);
        $monitor->collect();
        $stale = PlatformMonitorAlert::query()->where('key', ExchangeRateReadings::FRESHNESS)->sole();
        $this->assertSame('critical', $stale->severity);
        $this->assertSame(['EUR', 'JPY'], $stale->details['currency_codes']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);

        ExchangeRate::updateBatchRates(['EUR' => 1.06]);
        $monitor->recordResult(['EUR']);
        $this->assertSame(['JPY'], $stale->fresh()->details['currency_codes']);
        $this->assertDatabaseHas('platform_monitor_deliveries', ['alert_id' => $stale->id, 'event' => 'critical']);
        $this->assertDatabaseCount('platform_monitor_deliveries', 3);
    }

    public function test_backup_monitoring_is_retired_without_removing_its_schedule_or_history(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($admin);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $this->configureOperationsTelegram();
        $token = str_repeat('a', 40);
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_TOKEN)->firstOrFail()
            ->update(['secret_value' => $token]);
        $ping = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288120';
        SystemConfig::set(PlatformMonitoringSettings::BACKUP_PING_URL, $ping);
        Http::fake([$ping => Http::response('OK'), 'api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();
        config()->set('queue.default', 'database');
        $this->createJobsTable();
        $store = app(MonitorStore::class);
        $store->observe('backup', 'critical', ['stage' => 'backup-timeout'], immediate: true, at: now()->subDay());
        $store->observe('external:backup', 'critical', immediate: true, external: true);

        $this->artisan('platform:monitor')->assertSuccessful();
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, $store->unread($admin)->count());
        $this->assertDatabaseCount('platform_monitor_deliveries', 1);
        $this->assertDatabaseHas('platform_monitor_deliveries', ['attempts' => 0, 'sent_at' => null]);
        $this->assertSame(2, PlatformMonitorAlert::query()->whereIn('key', ['backup', 'external:backup'])->count());
        Livewire::test(PlatformMonitoring::class)
            ->assertDontSee(__('platform_monitoring.monitors.backup'))
            ->call('selectTab', 'alerts')
            ->assertDontSee(__('platform_monitoring.monitors.backup'))
            ->set('status', 'all')
            ->set('monitor', 'backup')
            ->assertSee(__('platform_monitoring.result_count', ['count' => 2]))
            ->call('selectTab', 'delivery')
            ->assertSee(__('platform_monitoring.delivery_stopped'));
        $this->withToken($token)->postJson(route('platform-monitoring.external', ['monitor' => 'backup']), [
            'status' => 'down', 'observed_at' => now()->toIso8601String(),
        ])->assertNotFound();
        $backup = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'db:backup:upload'));
        $this->assertSame('0 */6 * * *', $backup?->expression);
    }

    public function test_worker_heartbeats_read_the_current_database_urls(): void
    {
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $base = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e28812';
        Http::fake(['https://hc-ping.com/*' => Http::response('OK')]);
        Http::preventStrayRequests();
        $transport = app(MonitorTransport::class);

        foreach (array_keys(PlatformMonitoringSettings::QUEUE_PING_URLS) as $index => $queue) {
            $expected = $base.($index + 1);
            $key = PlatformMonitoringSettings::QUEUE_PING_URLS[$queue];
            SystemConfig::set($key, $expected);
            (new PlatformQueueProbe($queue))->handle($transport);
            Http::assertSent(fn ($request): bool => $request->method() === 'POST' && $request->url() === $expected);
            SystemConfig::set($key, '');
            (new PlatformQueueProbe($queue))->handle($transport);
        }
        Http::assertSentCount(4);
    }

    public function test_heartbeat_requires_an_acknowledgement_and_stores_no_credentials(): void
    {
        $url = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        $event = collect(app(Schedule::class)->events())->firstWhere('description', 'platform:scheduler-heartbeat');
        $this->assertNotNull($event);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, false);
        $this->assertFalse($event->filtersPass($this->app));
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        $this->assertTrue($event->filtersPass($this->app));

        SystemConfig::set(PlatformMonitoringSettings::SCHEDULER_PING_URL, $url);
        Http::fake([$url => Http::response('rate limited')]);
        Http::preventStrayRequests();
        app(MonitorTransport::class)->scheduler();

        $reading = app(MonitorStore::class)->readings()->get('scheduler');
        $this->assertSame('unknown', $reading->status);
        $this->assertSame(['probe' => 'failed'], $reading->details);
    }

    public function test_collection_sends_only_its_own_heartbeat_and_stops_on_a_collector_failure(): void
    {
        $collectorUrl = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        $deliveryUrl = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288126';
        Http::fake([$collectorUrl => Http::response('OK')]);
        Http::preventStrayRequests();
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['collector'], $collectorUrl);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['ops-delivery'], $deliveryUrl);
        SystemConfig::set('exchange.supported_currencies', ['USD', 'EUR']);
        config()->set('queue.default', 'database');
        $this->createJobsTable();

        $this->artisan('platform:monitor')->assertSuccessful();
        Schema::drop('exchange_rates');
        $this->artisan('platform:monitor')->assertFailed();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === $collectorUrl);
        $this->assertDatabaseHas('platform_monitor_readings', ['key' => 'collector', 'status' => 'healthy']);
        $this->assertDatabaseMissing('platform_monitor_readings', ['key' => 'ops-delivery']);
    }

    public function test_delivery_heartbeat_waits_until_a_failed_telegram_message_is_delivered(): void
    {
        $url = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        Http::fake([
            'api.telegram.org/*' => Http::sequence()->push(['ok' => false], 400)->push(['ok' => true]),
            $url => Http::response('OK'),
        ]);
        Http::preventStrayRequests();
        $this->freezeTime();
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['ops-delivery'], $url);
        $this->configureOperationsTelegram();
        app(MonitorStore::class)->observe('accounting', 'critical', immediate: true);

        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        Http::assertNotSent(fn ($request): bool => $request->url() === $url);

        $this->travel(2)->minutes();
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();

        Http::assertSent(fn ($request): bool => $request->url() === $url);
        $this->assertDatabaseHas('platform_monitor_readings', ['key' => 'ops-delivery', 'status' => 'healthy']);
    }

    public function test_delivery_heartbeat_stays_down_after_telegram_retries_are_exhausted(): void
    {
        $this->freezeTime();
        $url = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        Http::preventStrayRequests()->fake([
            'api.telegram.org/*' => Http::sequence()->push(['ok' => false], 400)->push(['ok' => true]),
            $url => Http::response('OK'),
        ]);
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['ops-delivery'], $url);
        $this->configureOperationsTelegram();
        app(MonitorStore::class)->observe('accounting', 'critical', immediate: true);
        $outbox = DB::table('platform_monitor_deliveries');
        $outbox->update(['attempts' => OpsDelivery::MAX_ATTEMPTS - 1]);

        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        $this->assertDatabaseHas('platform_monitor_deliveries', [
            'attempts' => OpsDelivery::MAX_ATTEMPTS,
            'sent_at' => null,
            'failure_reason' => 'rejected',
        ]);
        $this->travel(31)->minutes();
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        Http::assertNotSent(fn ($request): bool => $request->url() === $url);

        $outbox->update(['failure_reason' => null]);
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('platform_monitor_readings', ['key' => 'ops-delivery']);

        $outbox->update(['attempts' => 0, 'available_at' => now()]);
        $this->artisan('platform:monitor', ['--deliver' => true])->assertSuccessful();
        Http::assertSent(fn ($request): bool => $request->url() === $url);
        $this->assertDatabaseHas('platform_monitor_readings', ['key' => 'ops-delivery', 'status' => 'healthy']);
    }

    public function test_queue_read_failure_alerts_and_recovers_after_the_worker_consumes_again(): void
    {
        $this->freezeTime();
        config()->set('queue.default', 'database');
        $this->createJobsTable();
        Schema::rename('jobs', 'unavailable_test_jobs');
        $this->configureOperationsTelegram();
        $queues = app(QueueReadings::class);

        $queues->collect();

        $alert = PlatformMonitorAlert::query()->where('key', 'worker:notifications')->sole();
        $this->assertSame('queue-data-unavailable', $alert->details['stage']);
        $this->assertDatabaseHas('platform_monitor_readings', ['key' => 'queue:notifications:SendOrderNotificationJob', 'status' => 'unknown']);
        $this->assertDatabaseHas('platform_monitor_deliveries', ['alert_id' => $alert->id, 'event' => 'critical']);

        Schema::rename('unavailable_test_jobs', 'jobs');
        Cache::put('platform-monitor:worker:notifications', now()->timestamp, 600);
        $queues->collect();
        $this->assertNull($alert->refresh()->resolved_at);
        $this->travel(1)->minute();
        $queues->collect();

        $this->assertNotNull($alert->refresh()->resolved_at);
        $this->assertDatabaseHas('platform_monitor_deliveries', ['alert_id' => $alert->id, 'event' => 'resolved']);
    }

    public function test_overview_shows_probe_age_only_when_a_worker_has_consumed_it(): void
    {
        $this->freezeTime();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));
        config()->set('queue.default', 'database');
        $this->createJobsTable();
        Cache::put('platform-monitor:worker:notifications', now()->subSeconds(58)->timestamp, 600);
        Cache::put('platform-monitor:worker-start:payment-links', now()->subSeconds(180)->timestamp, 600);

        $queues = app(QueueReadings::class);
        $queues->collect();
        $page = Livewire::test(PlatformMonitoring::class)
            ->assertSee(__('platform_monitoring.probe_last_consumed', ['seconds' => 58]))
            ->assertDontSee(__('platform_monitoring.probe_last_consumed', ['seconds' => 180]));

        $this->travel(3)->minutes();
        $queues->collect();
        $page->call('refreshMonitoring')
            ->assertSee(__('platform_monitoring.probe_last_consumed', ['seconds' => 238]))
            ->assertDontSee(__('platform_monitoring.probe_last_consumed', ['seconds' => 360]));
    }

    public function test_local_queue_probe_timeout_still_enqueues_telegram_when_external_ping_is_configured(): void
    {
        config()->set('queue.default', 'database');
        $this->createJobsTable();
        $this->configureOperationsTelegram();
        SystemConfig::set(PlatformMonitoringSettings::QUEUE_PING_URLS['notifications'], 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125');
        Cache::put('platform-monitor:worker:notifications', now()->subHour()->timestamp, 600);

        app(QueueReadings::class)->collect();

        $alert = PlatformMonitorAlert::query()->where('key', 'worker:notifications')->sole();
        $this->assertSame('queue-probe-timeout', $alert->details['stage']);
        $this->assertDatabaseHas('platform_monitor_deliveries', ['alert_id' => $alert->id, 'event' => 'critical']);
    }

    public function test_scheduler_url_migration_preserves_an_existing_address(): void
    {
        $url = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        $setting = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::SCHEDULER_PING_URL)->firstOrFail();
        $migration = require database_path('migrations/2026_12_15_162407_store_scheduler_ping_url_as_text.php');

        SystemConfig::set(PlatformMonitoringSettings::SCHEDULER_PING_URL, $url);
        $migration->down();
        $this->assertSame(SystemConfig::TYPE_SECRET, $setting->refresh()->value_type);
        $this->assertSame($url, $setting->secret_value);
        $this->assertNull($setting->config_value);

        $migration->up();
        $this->assertSame(SystemConfig::TYPE_STRING, $setting->refresh()->value_type);
        $this->assertNull($setting->getRawOriginal('secret_value'));
        $this->assertSame($url, PlatformMonitoringSettings::schedulerPingUrl());
    }

    private function configureOperationsTelegram(): void
    {
        SystemConfig::set(PlatformMonitoringSettings::TELEGRAM_CHAT_ID, '-100123');
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN)->firstOrFail()
            ->update(['secret_value' => '123456:test_token']);
    }
}
