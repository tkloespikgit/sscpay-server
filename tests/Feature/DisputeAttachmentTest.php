<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderDisputeEventResource;
use App\Filament\Resources\OrderDisputeEventResource\Pages\ListOrderDisputeEvents;
use App\Filament\Resources\OrderDisputeEventResource\Pages\ViewOrderDisputeEvent;
use App\Filament\Resources\OrderDisputeEventResource\RelationManagers\OrderDisputeEventRepliesRelationManager;
use App\Filament\Resources\SystemConfigResource;
use App\Filament\Resources\SystemConfigResource\Pages\EditSystemConfig;
use App\Livewire\PlatformMonitorBell;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderDisputeEvent;
use App\Models\OrderDisputeEventReply;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\DisputeReplyReadService;
use App\Support\DisputeAttachments;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Livewire\Sidebar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

/**
 * 争议审核事件的图片凭证：详情页要渲染出灯箱（放大 + 下载），
 * 下载路由要挡住未登录、无权限和跨商户的访问。
 */
class DisputeAttachmentTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    private const IMAGE_PATH = 'merchants/1/dispute-events/2026-09-22/evidence.jpg';

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('oss');

        $this->createMerchantAndApplication();
        $this->order = $this->makeOrder('SSC-1', 'M-1', ['status' => 'paid']);
    }

    public function test_detail_page_renders_lightbox_with_download_link(): void
    {
        $event = $this->makeEvent([self::IMAGE_PATH]);

        Filament::setCurrentPanel('admin');

        // 下载地址是 JSON 编码进 Alpine 的 x-data 里的（斜杠被转义），
        // 所以断言拆成"路由前缀 + download 标记"，不比对完整 URL 字符串。
        Livewire::actingAs($this->superAdmin())
            ->test(ViewOrderDisputeEvent::class, ['record' => $event->getKey()])
            ->assertSee('dispute-attachments')
            ->assertSee('download=1')
            ->assertSee(__('admin.order_dispute_event.fields.images'))
            ->assertSee(__('admin.order_dispute_event.images_viewer.download'));

        $this->assertSame(
            $this->url($event, download: true),
            DisputeAttachments::for($event)[0]['download'],
        );
    }

    public function test_reply_timeline_displays_newest_replies_first_with_their_own_attachments(): void
    {
        $event = $this->makeEvent([]);
        $admin = $this->superAdmin();
        $time = now()->startOfSecond();

        foreach ([
            ['<p>Later follow-up</p>', $time, []],
            ['<p>Initial update</p>', $time->copy()->subMinute(), [self::IMAGE_PATH]],
            ['<p>Final follow-up</p>', $time, []],
        ] as [$content, $createdAt, $images]) {
            $event->replies()->make([
                'merchant_id' => $event->merchant_id,
                'operator_id' => $admin->id,
                'content' => $content,
                'images' => $images,
            ])->forceFill(['created_at' => $createdAt])->save();
        }

        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(OrderDisputeEventRepliesRelationManager::class, ['ownerRecord' => $event, 'pageClass' => ViewOrderDisputeEvent::class])
            ->assertSee(__('admin.order_dispute_event_reply.title'))
            ->assertSee($admin->name)
            ->assertSeeInOrder(['Final follow-up', 'Later follow-up', 'Initial update', 'evidence.jpg'])
            ->assertSeeHtml('<time datetime="');
    }

    public function test_unread_badges_filter_disputes_and_ignore_own_and_preexisting_replies(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = $this->superAdmin();
        $operator = User::factory()->create();
        $event = $this->makeEvent([]);
        $emptyOrder = $this->makeOrder('SSC-2', 'M-2');
        $empty = $this->makeEvent([], ['event_no' => 'CASE-2', 'order_id' => $emptyOrder->id, 'order_no' => $emptyOrder->order_no]);

        $old = $this->addReply($event, $operator, 'Old reply');
        DB::table('system_configs')->where('config_key', DisputeReplyReadService::BASELINE_CONFIG_KEY)
            ->update(['config_value' => (string) $old->id]);
        $this->addReply($event, $admin, 'Own reply');
        $this->addReply($event, $operator, 'New reply');
        $this->addReply($event, $operator, 'Another new reply');

        $list = Livewire::actingAs($admin)->test(ListOrderDisputeEvents::class)
            ->assertCanSeeTableRecords([$event, $empty])
            ->assertSee(__('admin.order_dispute_event.unread.badge', ['count' => 2]));

        $unreadFilter = $list->instance()->getTable()->getFilter('unread_replies');
        $this->assertInstanceOf(Hidden::class, $unreadFilter->getSchemaComponents()[0]);
        $this->assertSame(['default' => 'hidden'], $unreadFilter->getColumnSpan());

        $item = OrderDisputeEventResource::getNavigationItems()[0];
        $this->assertSame('1', $item->getBadge());
        $this->assertStringContainsString('filters%5Bunread_replies%5D%5BisActive%5D=1', $item->getExtraAttributeBag()->get('data-dispute-unread-url'));
        Livewire::test(Sidebar::class)->assertSeeHtml('data-dispute-unread-url=')->assertSeeHtml('fi-sidebar-item-badge-ctn');

        $list->set('tableDeferredFilters.order_no.order_no', $event->order_no)
            ->call('setUnreadRepliesFilter', true)
            ->assertSet('tableDeferredFilters.order_no.order_no', $event->order_no)
            ->assertSet('tableDeferredFilters.unread_replies.isActive', true)
            ->assertCanSeeTableRecords([$event])->assertCanNotSeeTableRecords([$empty])
            ->call('setUnreadRepliesFilter', false)
            ->assertSet('tableDeferredFilters.order_no.order_no', $event->order_no)
            ->assertSet('tableDeferredFilters.unread_replies.isActive', false)
            ->assertCanSeeTableRecords([$event, $empty])
            ->call('applyTableFilters')
            ->assertCanSeeTableRecords([$event])->assertCanNotSeeTableRecords([$empty])
            ->call('setUnreadRepliesFilter', true)
            ->call('resetTableFiltersForm')
            ->assertSet('tableFilters.unread_replies.isActive', false)
            ->assertCanSeeTableRecords([$event, $empty]);

        Livewire::withQueryParams(['filters' => ['unread_replies' => ['isActive' => '1']]])
            ->test(ListOrderDisputeEvents::class)
            ->assertCanSeeTableRecords([$event])->assertCanNotSeeTableRecords([$empty]);
    }

    public function test_bell_previews_unread_disputes_and_clears_reminder_after_reading(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $operator = User::factory()->create();
        $event = $this->makeEvent([]);
        $reply = $this->addReply($event, $operator, 'Waiting for a response');
        $ownOrder = $this->makeOrder('SSC-2', 'M-2');
        $own = $this->makeEvent([], ['event_no' => 'OWN-REPLY-CASE', 'order_id' => $ownOrder->id, 'order_no' => $ownOrder->order_no]);
        $this->addReply($own, $admin, 'Own reply');

        $bell = Livewire::actingAs($admin)->test(PlatformMonitorBell::class)
            ->assertSee($event->event_no)
            ->assertSeeHtml(OrderDisputeEventResource::getUrl('view', ['record' => $event], panel: 'admin'))
            ->assertDontSee($own->event_no)
            ->assertSeeHtml('fi-icon-btn-badge-ctn')
            ->assertSeeHtml('data-pending="true"');

        app(DisputeReplyReadService::class)->markRead($admin, $event->id, [$reply->id]);
        $bell->call('refreshAlerts')->assertDontSee($event->event_no)
            ->assertDontSeeHtml('fi-icon-btn-badge-ctn')
            ->assertSeeHtml('data-pending="false"');
    }

    public function test_unread_baseline_is_stored_but_cannot_be_edited_from_system_configuration(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->superAdmin());
        $baseline = SystemConfig::query()->where('config_key', DisputeReplyReadService::BASELINE_CONFIG_KEY)->firstOrFail();

        $this->assertFalse(SystemConfigResource::getEloquentQuery()->whereKey($baseline->id)->exists());
        $this->assertFalse(SystemConfigResource::canEdit($baseline));
        Livewire::test(EditSystemConfig::class, ['record' => $baseline->getKey()])->assertNotFound();
        $this->assertSame((int) $baseline->config_value, app(DisputeReplyReadService::class)->baseline());
    }

    public function test_marking_the_loaded_page_is_idempotent_and_keeps_unseen_and_concurrent_replies_unread(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = $this->superAdmin();
        $operator = User::factory()->create();
        $otherViewer = User::factory()->create(['is_super_admin' => true]);
        $event = $this->makeEvent([]);
        $replies = collect(range(1, 6))->map(fn (int $number) => $this->addReply($event, $operator, 'Evidence '.$number));

        $thread = Livewire::actingAs($admin)
            ->test(OrderDisputeEventRepliesRelationManager::class, ['ownerRecord' => $event, 'pageClass' => ViewOrderDisputeEvent::class])
            ->set('tableRecordsPerPage', 5);
        $html = html_entity_decode($thread->html());
        preg_match("/markReplyPageRead\\('([^']+)'\\)/", $html, $matches);
        $this->assertNotEmpty($matches[1] ?? null);

        $newReply = $this->addReply($event, $operator, 'Arrived after render');
        $thread->call('markReplyPageRead', $matches[1])->call('markReplyPageRead', $matches[1])->assertOk();

        $this->assertDatabaseCount('dispute_reply_reads', 5);
        $this->assertDatabaseMissing('dispute_reply_reads', ['user_id' => $admin->id, 'reply_id' => $newReply->id]);
        $this->assertDatabaseMissing('dispute_reply_reads', ['user_id' => $admin->id, 'reply_id' => $replies->first()->id]);
        $reads = app(DisputeReplyReadService::class);
        $this->assertSame(2, $reads->unreadReplies($event->replies()->getQuery(), $admin, 0)->count());

        $this->actingAs($otherViewer);
        $this->assertSame(7, $reads->unreadReplies($event->replies()->getQuery(), $otherViewer, 0)->count());
        Livewire::test(OrderDisputeEventRepliesRelationManager::class, ['ownerRecord' => $event, 'pageClass' => ViewOrderDisputeEvent::class])
            ->call('markReplyPageRead', $matches[1])->assertForbidden();
    }

    public function test_a_merchant_cannot_count_or_mark_a_foreign_disputes_replies(): void
    {
        Filament::setCurrentPanel('merchant');
        $event = $this->makeEvent([]);
        $reply = $this->addReply($event, $this->superAdmin(), 'Another merchant’s reply');
        $foreignMerchant = Merchant::create([
            'name' => 'Foreign Merchant',
            'contact_person' => 'Foreign Contact',
            'contact_phone' => '123456',
            'contact_email' => 'foreign@example.com',
        ]);
        $viewer = User::factory()->create(['merchant_id' => $foreignMerchant->id]);
        $viewer->givePermissionTo(Permissions::ORDER_DISPUTES_VIEW);
        $this->actingAs($viewer);

        $reads = app(DisputeReplyReadService::class);
        $this->assertSame(0, $reads->eventCount($viewer));
        $receipt = $reads->receiptForPage($event, [$reply->id]);

        Livewire::test(OrderDisputeEventRepliesRelationManager::class, ['ownerRecord' => $event, 'pageClass' => ViewOrderDisputeEvent::class])
            ->call('markReplyPageRead', $receipt)->assertNotFound();
        $this->assertDatabaseCount('dispute_reply_reads', 0);
    }

    public function test_download_streams_the_file_as_an_attachment(): void
    {
        Storage::disk('oss')->put(self::IMAGE_PATH, 'fake-image-bytes');

        $event = $this->makeEvent([self::IMAGE_PATH]);

        $response = $this->actingAs($this->superAdmin())->get($this->url($event, download: true));

        $response->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('evidence.jpg', $response->headers->get('content-disposition'));
        $this->assertSame('fake-image-bytes', $response->streamedContent());
    }

    public function test_inline_preview_does_not_force_a_download(): void
    {
        Storage::disk('oss')->put(self::IMAGE_PATH, 'fake-image-bytes');

        $event = $this->makeEvent([self::IMAGE_PATH]);

        $response = $this->actingAs($this->superAdmin())->get($this->url($event));

        $response->assertOk();
        $this->assertStringNotContainsString('attachment', (string) $response->headers->get('content-disposition'));
    }

    public function test_guests_cannot_download(): void
    {
        Storage::disk('oss')->put(self::IMAGE_PATH, 'fake-image-bytes');

        $event = $this->makeEvent([self::IMAGE_PATH]);

        $this->get($this->url($event, download: true))->assertForbidden();
    }

    public function test_another_merchants_user_gets_404(): void
    {
        Storage::disk('oss')->put(self::IMAGE_PATH, 'fake-image-bytes');

        $event = $this->makeEvent([self::IMAGE_PATH]);

        $other = Merchant::create([
            'name' => 'Other Merchant',
            'contact_person' => 'Other',
            'contact_phone' => '654321',
            'contact_email' => 'other@example.com',
        ]);

        $outsider = User::create([
            'name' => 'Outsider',
            'email' => 'outsider@example.com',
            'password' => bcrypt('secret'),
            'merchant_id' => $other->id,
        ]);
        $outsider->givePermissionTo(Permissions::ORDER_DISPUTES_VIEW);

        // MerchantScope 把记录挡在查询之外，所以是 404 而不是 403
        $this->actingAs($outsider)->get($this->url($event, download: true))->assertNotFound();
    }

    public function test_user_without_dispute_permission_is_forbidden(): void
    {
        Storage::disk('oss')->put(self::IMAGE_PATH, 'fake-image-bytes');

        $event = $this->makeEvent([self::IMAGE_PATH]);

        $user = User::create([
            'name' => 'No Permission',
            'email' => 'nope@example.com',
            'password' => bcrypt('secret'),
            'merchant_id' => $this->merchant->id,
        ]);

        $this->actingAs($user)->get($this->url($event, download: true))->assertForbidden();
    }

    public function test_out_of_range_index_is_404(): void
    {
        $event = $this->makeEvent([self::IMAGE_PATH]);

        $this->actingAs($this->superAdmin())
            ->get($this->url($event, index: 7, download: true))
            ->assertNotFound();
    }

    private function url(OrderDisputeEvent $event, int $index = 0, bool $download = false): string
    {
        return route('dispute-attachments.show', array_filter([
            'type' => 'event',
            'record' => $event->getKey(),
            'index' => $index,
            'download' => $download ? 1 : null,
        ], fn ($value) => $value !== null));
    }

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'root@example.com'],
            ['name' => 'Root', 'password' => bcrypt('secret'), 'is_super_admin' => true],
        );
    }

    private function addReply(OrderDisputeEvent $event, User $operator, string $content): OrderDisputeEventReply
    {
        return $event->replies()->create([
            'merchant_id' => $event->merchant_id,
            'operator_id' => $operator->id,
            'content' => $content,
        ]);
    }

    private function makeEvent(array $images, array $overrides = []): OrderDisputeEvent
    {
        return OrderDisputeEvent::create([
            'merchant_id' => $this->merchant->id,
            'order_id' => $this->order->id,
            'order_no' => $this->order->order_no,
            'event_no' => 'CASE-1',
            'status' => OrderDisputeEvent::STATUS_PROCESSING,
            'reason' => '<p>客户申诉</p>',
            'images' => $images,
            'final_action' => OrderDisputeEvent::FINAL_ACTION_REFUND,
            'deadline_value' => 3,
            'deadline_unit' => OrderDisputeEvent::DEADLINE_UNIT_DAYS,
            'deadline_hours' => 72,
            'frozen_amount' => '100.00',
            'opened_by' => $this->superAdmin()->id,
            'opened_at' => now(),
            'due_at' => now()->addDays(3),
            ...$overrides,
        ]);
    }
}
