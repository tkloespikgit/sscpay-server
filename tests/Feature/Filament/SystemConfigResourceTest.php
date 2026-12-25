<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\SystemConfigResource\Pages\EditSystemConfig;
use App\Filament\Resources\SystemConfigResource\Pages\ListSystemConfigs;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Models\TelegramBot;
use App\Models\User;
use App\Services\MerchantRoleProvisioningService;
use App\Services\PlatformMonitoring\MonitorTransport;
use App\Support\OrderStatusColor;
use App\Support\PlatformMonitoringSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SystemConfigResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    public function test_group_tabs_filter_existing_and_new_groups_without_hiding_their_configuration(): void
    {
        Filament::bootCurrentPanel();
        $exchange = $this->config('test.exchange', 'exchange', SystemConfig::TYPE_NUMBER, '2');
        $custom = $this->config('test.custom', 'custom_group', SystemConfig::TYPE_STRING, 'custom');
        $ungrouped = $this->config('test.ungrouped', null, SystemConfig::TYPE_STRING, 'ungrouped');
        $reservedGroup = $this->config('test.reserved_group', 'all', SystemConfig::TYPE_STRING, 'reserved group');
        $this->actingAs($this->superAdmin());

        $component = Livewire::test(ListSystemConfigs::class)
            ->searchTable('test.')
            ->assertOk()
            ->assertCanSeeTableRecords([$exchange, $custom, $ungrouped, $reservedGroup])
            ->set('activeTab', 'group:exchange')
            ->assertSet('tableFilters.group.value', 'group:exchange')
            ->assertCanSeeTableRecords([$exchange])
            ->assertCanNotSeeTableRecords([$custom])
            ->set('activeTab', 'group:custom_group')
            ->assertCanSeeTableRecords([$custom])
            ->assertCanNotSeeTableRecords([$exchange, $ungrouped])
            ->call('applyOrderHeaderFilter', 'group', 'group:exchange')
            ->assertSet('activeTab', 'group:exchange')
            ->assertCanSeeTableRecords([$exchange])
            ->assertCanNotSeeTableRecords([$custom])
            ->set('activeTab', 'ungrouped')
            ->assertCanSeeTableRecords([$ungrouped])
            ->assertCanNotSeeTableRecords([$exchange, $custom])
            ->set('activeTab', 'group:all')
            ->assertCanSeeTableRecords([$reservedGroup])
            ->assertCanNotSeeTableRecords([$exchange, $custom, $ungrouped])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$exchange, $custom, $ungrouped, $reservedGroup])
            ->assertSeeHtmlInOrder(['data-order-header-filter="group"', 'data-order-header-filter="value_type"'])
            ->call('applyOrderHeaderFilter', 'group', 'ungrouped')
            ->assertSet('activeTab', 'ungrouped')
            ->assertCanSeeTableRecords([$ungrouped])
            ->assertCanNotSeeTableRecords([$exchange, $custom, $reservedGroup])
            ->call('applyOrderHeaderFilter', 'group', '')
            ->assertSet('activeTab', 'all')
            ->call('applyOrderHeaderFilter', 'value_type', SystemConfig::TYPE_NUMBER)
            ->assertCanSeeTableRecords([$exchange])
            ->assertCanNotSeeTableRecords([$custom, $ungrouped, $reservedGroup])
            ->set('tableDeferredFilters.value_type.value', SystemConfig::TYPE_STRING)
            ->set('activeTab', 'group:exchange')
            ->assertSet('tableDeferredFilters.value_type.value', SystemConfig::TYPE_STRING)
            ->assertCanSeeTableRecords([$exchange])
            ->call('resetTableFiltersForm')
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$exchange, $custom, $ungrouped, $reservedGroup]);

        $this->assertSame(1, (int) $component->instance()->getTabs()['group:custom_group']->getBadge());

        Livewire::withQueryParams(['tab' => 'group:custom_group'])->test(ListSystemConfigs::class)
            ->assertSet('tableFilters.group.value', 'group:custom_group')
            ->assertCanSeeTableRecords([$custom])
            ->assertCanNotSeeTableRecords([$exchange]);

        Livewire::withQueryParams(['filters' => ['group' => ['value' => 'all']]])->test(ListSystemConfigs::class)
            ->assertSet('activeTab', 'group:all')
            ->assertCanSeeTableRecords([$reservedGroup])
            ->assertCanNotSeeTableRecords([$custom, $exchange]);
    }

    public function test_merchant_order_callback_settings_move_to_monitoring_and_keep_existing_values(): void
    {
        Filament::bootCurrentPanel();
        $this->actingAs($this->superAdmin());
        $settings = [
            $this->config('notify.max_attempts', 'notify', SystemConfig::TYPE_NUMBER, '8', '最大尝试次数'),
            $this->config('notify.retry_intervals_seconds', 'notify', SystemConfig::TYPE_JSON, '[15,60,240]', '重试间隔'),
            $this->config('notify.response_body_max_length', 'notify', SystemConfig::TYPE_NUMBER, '3210', '响应长度上限'),
        ];
        $unrelated = $this->config('notify.unchanged', 'notify', SystemConfig::TYPE_STRING, 'unchanged');
        $migration = require database_path('migrations/2026_12_17_163617_move_merchant_order_callback_settings_to_platform_monitoring.php');

        $migration->up();

        foreach ($settings as $setting) {
            $this->assertDatabaseHas('system_configs', [
                'id' => $setting->id,
                'config_key' => $setting->config_key,
                'config_value' => $setting->config_value,
                'value_type' => $setting->value_type,
                'group' => 'platform_monitoring',
                'description' => '商户订单回调：'.$setting->description,
            ]);
        }

        Livewire::test(ListSystemConfigs::class)
            ->set('tableRecordsPerPage', 50)
            ->set('activeTab', 'group:platform_monitoring')
            ->assertCanSeeTableRecords($settings)
            ->assertCanNotSeeTableRecords([$unrelated]);
    }

    public function test_the_list_can_search_configuration_keys_and_descriptions(): void
    {
        $keyMatch = $this->config('test.searchable_key', 'order', SystemConfig::TYPE_STRING, 'one');
        $descriptionMatch = $this->config('test.description', 'order', SystemConfig::TYPE_STRING, 'two', '订单重试策略');
        $this->actingAs($this->superAdmin());

        Livewire::test(ListSystemConfigs::class)
            ->searchTable('searchable_key')
            ->assertCanSeeTableRecords([$keyMatch])
            ->assertCanNotSeeTableRecords([$descriptionMatch])
            ->searchTable('订单重试策略')
            ->assertCanSeeTableRecords([$descriptionMatch])
            ->assertCanNotSeeTableRecords([$keyMatch]);
    }

    #[DataProvider('editableConfigurationTypes')]
    public function test_modal_edits_preserve_value_types_and_refresh_cached_values(
        string $type,
        string $originalValue,
        array $formData,
        string $savedValue,
    ): void {
        $config = $this->config('test.edit.'.$type, 'order', $type, $originalValue);
        $this->actingAs($this->superAdmin());
        $this->assertSame($originalValue, SystemConfig::get($config->config_key));

        Livewire::test(ListSystemConfigs::class)
            ->callAction(TestAction::make('edit')->table($config), $formData)
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame($savedValue, $config->refresh()->config_value);
        $this->assertSame($type, $config->value_type);
        $this->assertSame($savedValue, SystemConfig::get($config->config_key));
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>, string}>
     */
    public static function editableConfigurationTypes(): array
    {
        return [
            'string' => [SystemConfig::TYPE_STRING, 'old', ['value_string' => 'updated'], 'updated'],
            'number' => [SystemConfig::TYPE_NUMBER, '1.25', ['value_number' => '2.75'], '2.75'],
            'boolean' => [SystemConfig::TYPE_BOOLEAN, 'true', ['value_boolean' => false], 'false'],
            'numeric JSON list' => [SystemConfig::TYPE_JSON, '[30,300]', ['value_json' => [
                ['value' => '60'],
                ['value' => '600'],
            ]], '[60,600]'],
        ];
    }

    public function test_opening_the_edit_action_fills_a_modal_and_cancelling_keeps_the_saved_value(): void
    {
        $config = $this->config('test.cancel', 'order', SystemConfig::TYPE_STRING, 'original', '配置使用说明');
        $this->actingAs($this->superAdmin());
        $action = TestAction::make('edit')->table($config);

        $component = Livewire::test(ListSystemConfigs::class)
            ->searchTable($config->config_key);
        $table = $component->instance()->getTable();
        $this->assertNull($table->getRecordUrl($config));
        $this->assertNull($table->getAction('edit')->record($config)->getUrl());

        $component
            ->mountAction($action)
            ->assertActionMounted($action)
            ->assertActionDataSet(['value_string' => 'original'])
            ->assertSee('配置使用说明')
            ->fillForm(['value_string' => 'unsaved'])
            ->unmountAction()
            ->assertActionNotMounted($action);

        $this->assertSame('original', $config->refresh()->config_value);
    }

    public function test_modal_edits_cannot_change_read_only_configuration_metadata(): void
    {
        $config = $this->config('test.metadata', 'order', SystemConfig::TYPE_STRING, 'original', 'Original description');
        $this->actingAs($this->superAdmin());

        Livewire::test(ListSystemConfigs::class)
            ->callAction(TestAction::make('edit')->table($config), [
                'config_key' => 'test.forged',
                'group' => 'security',
                'description' => 'Forged description',
                'value_string' => 'updated',
                'config_value' => 'forged',
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('system_configs', [
            'id' => $config->id,
            'config_key' => 'test.metadata',
            'group' => 'order',
            'value_type' => SystemConfig::TYPE_STRING,
            'description' => 'Original description',
            'config_value' => 'updated',
        ]);
    }

    public function test_monitoring_settings_can_be_saved_with_a_plain_text_scheduler_ping_url(): void
    {
        $this->actingAs($this->superAdmin());
        $enabled = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::ENABLED)->firstOrFail();
        $pingUrl = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::SCHEDULER_PING_URL)->firstOrFail();
        $url = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        $action = TestAction::make('edit')->table($pingUrl);
        $monitoring = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')
            ->set('tableRecordsPerPage', 25)
            ->assertCanSeeTableRecords([$enabled, $pingUrl]);

        $monitoring->callAction(TestAction::make('edit')->table($enabled), ['value_boolean' => true])
            ->assertHasNoActionErrors();
        $this->assertTrue(PlatformMonitoringSettings::enabled());

        $monitoring->callAction($action, ['value_string' => 'https://invalid.example/heartbeat'])
            ->assertHasActionErrors(['value_string' => 'regex'])
            ->unmountAction();
        $monitoring->callAction($action, ['value_string' => $url])
            ->assertHasNoActionErrors();
        $this->assertSame($url, $pingUrl->refresh()->config_value);
        $this->assertNull($pingUrl->getRawOriginal('secret_value'));
        $this->assertSame($url, PlatformMonitoringSettings::schedulerPingUrl());

        $monitoring->assertSee($url)->mountAction($action)
            ->assertActionDataSet(['value_string' => $url])->unmountAction();
        $monitoring->callAction($action, ['value_string' => ''])->assertHasNoActionErrors();
        $this->assertNull(PlatformMonitoringSettings::schedulerPingUrl());

        $monitoring->callAction(TestAction::make('edit')->table($enabled), ['value_boolean' => false])
            ->assertHasNoActionErrors();
        $this->assertFalse(PlatformMonitoringSettings::enabled());
    }

    public function test_external_monitor_provider_and_hetrixtools_id_can_be_saved_independently(): void
    {
        $this->actingAs($this->superAdmin());
        $website = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::EXTERNAL_PROVIDERS['website'])->firstOrFail();
        $collector = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::EXTERNAL_PROVIDERS['collector'])->firstOrFail();
        $ping = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::PIPELINE_PING_URLS['collector'])->firstOrFail();
        $list = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')->set('tableRecordsPerPage', 50);
        $websiteAction = TestAction::make('edit')->table($website);
        $id = str_repeat('a', 32);

        $list->mountAction($websiteAction)->assertActionDataSet(['external_provider' => 'healthchecks'])->unmountAction();
        $list->callAction($websiteAction, ['external_provider' => 'hetrixtools', 'hetrixtools_monitor_id' => $id])
            ->assertHasNoActionErrors();
        $this->assertSame('hetrixtools', PlatformMonitoringSettings::externalBinding('website')['provider']->value);
        $this->assertSame('healthchecks', PlatformMonitoringSettings::externalBinding('collector')['provider']->value);

        $collectorAction = TestAction::make('edit')->table($collector);
        $list->callAction($collectorAction, ['external_provider' => 'hetrixtools', 'hetrixtools_monitor_id' => $id])
            ->assertHasActionErrors(['hetrixtools_monitor_id'])->unmountAction();
        $list->callAction($collectorAction, ['external_provider' => 'hetrixtools', 'hetrixtools_monitor_id' => str_repeat('b', 32)])
            ->assertHasNoActionErrors();
        $url = 'https://sm.hetrixtools.net/hb/?s=collector';
        $list->callAction(TestAction::make('edit')->table($ping), ['value_string' => $url])->assertHasNoActionErrors();
        $this->assertSame($url, PlatformMonitoringSettings::pipelinePingUrl('collector'));
    }

    public function test_monitoring_switch_explains_the_selected_state_before_saving(): void
    {
        $this->actingAs($this->superAdmin());
        $enabled = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::ENABLED)->firstOrFail();
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, false);

        Livewire::test(EditSystemConfig::class, ['record' => $enabled->id])
            ->assertSee(__('platform_monitoring.settings.switch_section'))
            ->assertSee(__('platform_monitoring.settings.switch_label'))
            ->assertSee(__('platform_monitoring.settings.switch_off'))
            ->fillForm(['value_boolean' => true])
            ->assertSee(__('platform_monitoring.settings.switch_on'));

        $this->assertFalse(PlatformMonitoringSettings::enabled());
    }

    public function test_monitoring_switch_pauses_only_healthchecks_heartbeats_and_restores_only_its_own_checks(): void
    {
        $this->actingAs($this->superAdmin());
        $enabled = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::ENABLED)->firstOrFail();
        $key = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_API_KEY)->firstOrFail();
        $secret = str_repeat('k', 32);
        $id = '732a6827-47db-48cc-b7ce-a7387e288125';
        $manual = '732a6827-47db-48cc-b7ce-a7387e288126';
        $base = 'https://healthchecks.io/api/v3/checks/';
        $statuses = [$id => 'up', $manual => 'paused'];
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::SCHEDULER_PING_URL, 'https://hc-ping.com/'.$id);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['collector'], 'https://hchk.io/'.$manual);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['ops-delivery'], 'https://sm.hetrixtools.net/hb/?s=delivery');
        SystemConfig::set(PlatformMonitoringSettings::EXTERNAL_PROVIDERS['ops-delivery'], '{"provider":"hetrixtools"}');
        Http::preventStrayRequests()->fake([
            $base.'*' => function ($request) use (&$statuses, $base, $secret) {
                $this->assertTrue($request->hasHeader('X-Api-Key', $secret));
                [$id, $action] = array_pad(explode('/', substr($request->url(), strlen($base))), 2, null);
                $this->assertArrayHasKey($id, $statuses);
                if ($action !== null) {
                    $statuses[$id] = $action === 'pause' ? 'paused' : 'new';
                }

                return Http::response(['uuid' => $id, 'status' => $statuses[$id]]);
            },
        ]);

        $list = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')->set('tableRecordsPerPage', 50)
            ->assertSee(PlatformMonitoringSettings::HEALTHCHECKS_TOKEN)
            ->assertSee(PlatformMonitoringSettings::HETRIXTOOLS_TOKEN)
            ->assertSee(__('platform_monitoring.settings.healthchecks_api_key'))
            ->assertSee(__('platform_monitoring.settings.healthchecks_token'))
            ->assertSee(__('platform_monitoring.settings.hetrixtools_token'));
        $keyAction = TestAction::make('edit')->table($key);
        $list->callAction($keyAction, ['value_secret' => $secret])->assertHasNoActionErrors();
        $this->assertSame($secret, SystemConfig::secret(PlatformMonitoringSettings::HEALTHCHECKS_API_KEY));
        $this->assertNotSame($secret, $key->refresh()->getRawOriginal('secret_value'));
        $this->assertNull($key->config_value);
        $list->mountAction($keyAction)->assertActionDataSet(['value_secret' => null])->assertDontSee($secret)->unmountAction();

        $toggle = TestAction::make('edit')->table($enabled);
        $list->callAction($toggle, ['value_boolean' => false])->assertHasNoActionErrors();
        $this->assertFalse(PlatformMonitoringSettings::enabled());
        $this->assertSame('paused', $statuses[$id]);

        Livewire::test(EditSystemConfig::class, ['record' => $enabled->id])->fillForm(['value_boolean' => true])
            ->call('save')->assertHasNoFormErrors();
        $this->assertTrue(PlatformMonitoringSettings::enabled());
        $this->assertSame('new', $statuses[$id]);

        app(MonitorTransport::class)->pipelineCompleted('collector');
        $this->assertSame('paused', $statuses[$manual]);
        Http::assertSentCount(6);
        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST' && str_contains($request->url(), $manual));
    }

    public function test_failed_healthchecks_pause_names_the_check_and_keeps_monitoring_enabled(): void
    {
        $this->actingAs($this->superAdmin());
        $enabled = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::ENABLED)->firstOrFail();
        $key = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_API_KEY)->firstOrFail();
        $key->update(['secret_value' => str_repeat('k', 32)]);
        $scheduler = '732a6827-47db-48cc-b7ce-a7387e288125';
        $collector = '732a6827-47db-48cc-b7ce-a7387e288126';
        $base = 'https://healthchecks.io/api/v3/checks/';
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::SCHEDULER_PING_URL, 'https://hc-ping.com/'.$scheduler);
        SystemConfig::set(PlatformMonitoringSettings::PIPELINE_PING_URLS['collector'], 'https://hc-ping.com/'.$collector);

        Http::preventStrayRequests()->fake([
            $base.$scheduler => Http::sequence()->push(['uuid' => $scheduler, 'status' => 'up'])->push(['uuid' => $scheduler, 'status' => 'paused']),
            $base.$scheduler.'/pause' => Http::response(['uuid' => $scheduler, 'status' => 'paused']),
            $base.$scheduler.'/resume' => Http::response(['uuid' => $scheduler, 'status' => 'new']),
            $base.$collector => Http::response(['uuid' => $collector, 'status' => 'up']),
            $base.$collector.'/pause' => Http::response([], 503),
        ]);

        Livewire::test(EditSystemConfig::class, ['record' => $enabled->id])->fillForm(['value_boolean' => false])
            ->call('save')->assertHasFormErrors(['value_boolean'])
            ->assertSee(__('platform_monitoring.settings.healthchecks_pause_failed', ['monitor' => __('platform_monitoring.monitors.collector')]));

        $this->assertTrue(PlatformMonitoringSettings::enabled());
        Http::assertSent(fn ($request): bool => $request->url() === $base.$scheduler.'/resume');
        Http::assertNotSent(fn ($request): bool => $request->url() === $base.$collector.'/resume');
    }

    public function test_failed_healthchecks_resume_can_be_retried_without_enabling_monitoring_early(): void
    {
        $this->actingAs($this->superAdmin());
        $enabled = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::ENABLED)->firstOrFail();
        SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_API_KEY)->firstOrFail()
            ->update(['secret_value' => str_repeat('k', 32)]);
        $id = '732a6827-47db-48cc-b7ce-a7387e288125';
        $check = 'https://healthchecks.io/api/v3/checks/'.$id;
        SystemConfig::set(PlatformMonitoringSettings::ENABLED, true);
        SystemConfig::set(PlatformMonitoringSettings::SCHEDULER_PING_URL, 'https://hc-ping.com/'.$id);
        Http::preventStrayRequests()->fake([
            $check => Http::sequence()->push(['uuid' => $id, 'status' => 'up'])->push(['uuid' => $id, 'status' => 'paused'])->push(['uuid' => $id, 'status' => 'paused']),
            $check.'/pause' => Http::response(['uuid' => $id, 'status' => 'paused']),
            $check.'/resume' => Http::sequence()->push([], 503)->push(['uuid' => $id, 'status' => 'new']),
        ]);

        $page = Livewire::test(EditSystemConfig::class, ['record' => $enabled->id]);
        $page->fillForm(['value_boolean' => false])->call('save')->assertHasNoFormErrors();
        $page->fillForm(['value_boolean' => true])->call('save')->assertHasFormErrors(['value_boolean']);
        $this->assertFalse(PlatformMonitoringSettings::enabled());

        $page->call('save')->assertHasNoFormErrors();
        $this->assertTrue(PlatformMonitoringSettings::enabled());
    }

    public function test_external_callback_token_is_encrypted_hidden_and_clearable(): void
    {
        $this->actingAs($this->superAdmin());
        $record = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_TOKEN)->firstOrFail();
        $action = TestAction::make('edit')->table($record);
        $token = str_repeat('0a', 32);
        $component = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')
            ->assertCanSeeTableRecords([$record]);

        $component->callAction($action, ['value_secret' => 'short-token'])
            ->assertHasActionErrors(['value_secret' => 'min'])->unmountAction();
        $component->callAction($action, ['value_secret' => $token])->assertHasNoActionErrors();
        $this->assertNull($record->refresh()->config_value);
        $this->assertNotSame($token, $record->getRawOriginal('secret_value'));
        $this->assertSame($token, PlatformMonitoringSettings::externalToken());
        $component->assertDontSee($token)->mountAction($action)
            ->assertActionDataSet(['value_secret' => null])->unmountAction();

        $component->callAction($action, ['clear_secret' => true])->assertHasNoActionErrors();
        $this->assertNull(PlatformMonitoringSettings::externalToken());
    }

    public function test_external_callback_token_generator_fills_the_form_without_rotating_until_saved(): void
    {
        $this->actingAs($this->superAdmin());
        $record = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::HEALTHCHECKS_TOKEN)->firstOrFail();
        $original = str_repeat('a', 40);
        $record->update(['secret_value' => $original]);
        $edit = TestAction::make('edit')->table($record);
        $generate = TestAction::make('generateExternalToken')->schemaComponent('value_secret');

        $component = Livewire::test(ListSystemConfigs::class)
            ->set('activeTab', 'group:platform_monitoring')
            ->mountAction($edit)
            ->fillForm(['clear_secret' => true])
            ->callAction($generate)
            ->assertSet('mountedActions.0.data.clear_secret', false);
        $token = $component->get('mountedActions.0.data.value_secret');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertSame($original, PlatformMonitoringSettings::externalToken());

        $component->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame($token, PlatformMonitoringSettings::externalToken());
        $component->mountAction($edit)->assertActionDataSet(['value_secret' => null]);
    }

    public function test_queue_and_pipeline_heartbeat_urls_are_optional_plain_text_settings(): void
    {
        $this->actingAs($this->superAdmin());
        $keys = [...array_values(PlatformMonitoringSettings::QUEUE_PING_URLS), ...array_values(PlatformMonitoringSettings::PIPELINE_PING_URLS)];
        $records = SystemConfig::query()->whereIn('config_key', $keys)->get();
        $this->assertCount(6, $records);
        $backup = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::BACKUP_PING_URL)->firstOrFail();
        $queue = $records->firstWhere('config_key', PlatformMonitoringSettings::QUEUE_PING_URLS['notifications']);
        $action = TestAction::make('edit')->table($queue);
        $url = 'https://hc-ping.com/732a6827-47db-48cc-b7ce-a7387e288125';
        $component = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')
            ->set('tableRecordsPerPage', 25)
            ->assertCanSeeTableRecords($records)
            ->assertCanNotSeeTableRecords([$backup]);

        $component->callAction($action, ['value_string' => $url.'/fail'])
            ->assertHasActionErrors(['value_string' => 'regex'])->unmountAction();
        $component->callAction($action, ['value_string' => $url])->assertHasNoActionErrors();
        $this->assertSame($url, $queue->refresh()->config_value);
        $this->assertNull($queue->getRawOriginal('secret_value'));
        $this->assertSame($url, PlatformMonitoringSettings::queuePingUrl('notifications'));

        $component->callAction($action, ['value_string' => ''])->assertHasNoActionErrors();
        $this->assertNull(PlatformMonitoringSettings::queuePingUrl('notifications'));

        $collector = $records->firstWhere('config_key', PlatformMonitoringSettings::PIPELINE_PING_URLS['collector']);
        $component->callAction(TestAction::make('edit')->table($collector), ['value_string' => $url])->assertHasNoActionErrors();
        $this->assertSame($url, PlatformMonitoringSettings::pipelinePingUrl('collector'));
    }

    public function test_operations_telegram_credentials_are_saved_with_the_requested_storage_types(): void
    {
        $this->actingAs($this->superAdmin());
        $token = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN)->firstOrFail();
        $chat = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::TELEGRAM_CHAT_ID)->firstOrFail();
        $tokenAction = TestAction::make('edit')->table($token);
        $chatAction = TestAction::make('edit')->table($chat);
        $value = '123456:abc_DEF';
        $groupId = '-1001234567890';
        $component = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')
            ->set('tableRecordsPerPage', 25)->assertCanSeeTableRecords([$token, $chat]);

        $component->callAction($tokenAction, ['value_secret' => 'invalid-token'])
            ->assertHasActionErrors(['value_secret' => 'regex'])->unmountAction();
        $component->callAction($chatAction, ['value_string' => '123456'])
            ->assertHasActionErrors(['value_string' => 'regex'])->unmountAction();
        $component->callAction($tokenAction, ['value_secret' => $value])->assertHasNoActionErrors();
        $this->assertNull(PlatformMonitoringSettings::telegramDestination());
        $component->callAction($chatAction, ['value_string' => $groupId])->assertHasNoActionErrors();

        $this->assertSame($groupId, $chat->refresh()->config_value);
        $this->assertNull($token->refresh()->config_value);
        $this->assertNotSame($value, $token->getRawOriginal('secret_value'));
        $this->assertSame(['token' => $value, 'chat_id' => $groupId], PlatformMonitoringSettings::telegramDestination());
        $component->assertDontSee($value)->mountAction($tokenAction)
            ->assertActionDataSet(['value_secret' => null])->unmountAction();
        $component->callAction($chatAction, ['value_string' => ''])->assertHasNoActionErrors();
        $this->assertNull(PlatformMonitoringSettings::telegramDestination());
    }

    public function test_operations_telegram_reuses_only_eligible_group_bindings_and_pins_the_destination(): void
    {
        $this->actingAs($this->superAdmin());
        $owner = $this->superAdmin();
        $record = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING)->firstOrFail();
        $attributes = ['user_id' => $owner->id, 'uses_platform_bot' => true, 'is_enabled' => true, 'bot_token' => ''];
        $group = TelegramBot::create($attributes + ['chat_id' => '-1001234567890', 'chat_type' => 'supergroup', 'chat_title' => 'Operations']);
        $private = TelegramBot::create([...$attributes, 'user_id' => $this->superAdmin()->id, 'chat_id' => '123456', 'chat_type' => 'private']);
        $wrongOwner = User::factory()->create(['is_super_admin' => false, 'status' => true, 'merchant_id' => null]);
        $wrongGroup = TelegramBot::create([...$attributes, 'user_id' => $wrongOwner->id, 'chat_id' => '-1002234567890', 'chat_type' => 'group']);
        config(['services.telegram.bot_token' => '123456:existing_platform_bot']);
        SystemConfig::set(PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN, '222222:legacy_operations_bot');
        SystemConfig::set(PlatformMonitoringSettings::TELEGRAM_CHAT_ID, '-1003234567890');

        $selected = $group->id.':'.$group->chat_id;
        $this->assertSame([$selected], array_keys(PlatformMonitoringSettings::telegramGroupOptions()));
        $action = TestAction::make('edit')->table($record);
        $component = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')
            ->set('tableRecordsPerPage', 25)->assertCanSeeTableRecords([$record]);
        foreach ([$private->id.':'.$private->chat_id, $wrongGroup->id.':'.$wrongGroup->chat_id, $group->id.':-1009999999999'] as $invalid) {
            $component->callAction($action, ['value_telegram_group_binding' => $invalid])
                ->assertHasActionErrors(['value_telegram_group_binding'])->unmountAction();
        }
        $component->callAction($action, ['value_telegram_group_binding' => $selected])
            ->assertHasNoActionErrors()->assertSee('Operations')
            ->assertDontSee('123456:existing_platform_bot')->assertDontSee('222222:legacy_operations_bot');
        $this->assertSame($selected, $record->refresh()->config_value);
        $this->assertNull($record->getRawOriginal('secret_value'));
        $this->assertSame(['token' => '123456:existing_platform_bot', 'chat_id' => '-1001234567890'], PlatformMonitoringSettings::telegramDestination());

        $owner->update(['status' => false]);
        $this->assertNull(PlatformMonitoringSettings::telegramDestination());
        $owner->update(['status' => true]);
        $group->update(['chat_id' => '-1008765432100']);
        $this->assertNull(PlatformMonitoringSettings::telegramDestination());
        $component->callAction($action, ['value_telegram_group_binding' => $selected])->assertHasActionErrors(['value_telegram_group_binding'])->unmountAction();
        $group->delete();
        $this->assertNull(PlatformMonitoringSettings::telegramDestination());

        $component->callAction($action, ['value_telegram_group_binding' => null])->assertHasNoActionErrors();
        $this->assertSame(['token' => '222222:legacy_operations_bot', 'chat_id' => '-1003234567890'], PlatformMonitoringSettings::telegramDestination());
    }

    public function test_openai_key_is_encrypted_hidden_and_can_be_retained_or_cleared(): void
    {
        $this->actingAs($this->superAdmin());
        $record = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::OPENAI_API_KEY)->firstOrFail();
        $model = SystemConfig::query()->where('config_key', PlatformMonitoringSettings::OPENAI_MODEL)->firstOrFail();
        $key = 'sk-proj-fictional-key_for-tests';
        $action = TestAction::make('edit')->table($record);

        $component = Livewire::test(ListSystemConfigs::class)->set('activeTab', 'group:platform_monitoring')
            ->set('tableRecordsPerPage', 25)->assertCanSeeTableRecords([$record, $model]);
        $component->callAction($action, ['value_secret' => "sk-bad\r\nHeader: bad"])
            ->assertHasActionErrors(['value_secret' => 'regex'])->unmountAction();
        $component->callAction($action, ['value_secret' => $key])->assertHasNoActionErrors()
            ->assertDontSee($key)->mountAction($action)
            ->assertActionDataSet(['value_secret' => null])->unmountAction();

        $this->assertNull($record->refresh()->config_value);
        $this->assertNotSame($key, $record->getRawOriginal('secret_value'));
        $this->assertSame($key, PlatformMonitoringSettings::openAiKey());
        $component->callAction($action, ['value_secret' => ''])->assertHasNoActionErrors();
        $this->assertSame($key, PlatformMonitoringSettings::openAiKey());

        $component->callAction(TestAction::make('edit')->table($model), ['value_string' => 'gpt-6.1-terra'])
            ->assertHasNoActionErrors();
        $this->assertSame('gpt-6.1-terra', PlatformMonitoringSettings::openAiModel());

        $component->callAction($action, ['clear_secret' => true])->assertHasNoActionErrors();
        $this->assertNull(PlatformMonitoringSettings::openAiKey());
    }

    public function test_modal_rejects_a_non_positive_payment_failure_limit(): void
    {
        $config = $this->config(PaymentMethod::MAX_FAILED_TIMES_CONFIG_KEY, 'payment', SystemConfig::TYPE_NUMBER, '5');
        $this->actingAs($this->superAdmin());

        Livewire::test(ListSystemConfigs::class)
            ->callAction(TestAction::make('edit')->table($config), ['value_number' => '0'])
            ->assertHasActionErrors(['value_number' => 'min']);

        $this->assertSame('5', $config->refresh()->config_value);
    }

    public function test_edit_page_explains_and_saves_zero_for_non_expiring_payment_links(): void
    {
        $config = $this->config('payment_link.expire_days', 'payment', SystemConfig::TYPE_NUMBER, '7');
        $this->actingAs($this->superAdmin());

        Livewire::test(EditSystemConfig::class, ['record' => $config->id])
            ->assertSee(__('admin.system_config.payment_link_expiry.helper'))
            ->fillForm(['value_number' => '0'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('0', $config->refresh()->config_value);
    }

    #[DataProvider('invalidPaymentLinkDays')]
    public function test_modal_rejects_invalid_payment_link_days(string $days, string $rule): void
    {
        $config = $this->config('payment_link.expire_days', 'payment', SystemConfig::TYPE_NUMBER, '7');
        $this->actingAs($this->superAdmin());

        Livewire::test(ListSystemConfigs::class)
            ->callAction(TestAction::make('edit')->table($config), ['value_number' => $days])
            ->assertHasActionErrors(['value_number' => $rule]);

        $this->assertSame('7', $config->refresh()->config_value);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidPaymentLinkDays(): array
    {
        return [
            'negative' => ['-1', 'min'],
            'fraction' => ['0.5', 'integer'],
        ];
    }

    public function test_modal_order_status_colors_keep_object_validation_and_can_save_an_empty_object(): void
    {
        $config = $this->config(OrderStatusColor::CONFIG_KEY, 'order', SystemConfig::TYPE_JSON, '{"paid":"success"}');
        $this->actingAs($this->superAdmin());
        $action = TestAction::make('edit')->table($config);

        $component = Livewire::test(ListSystemConfigs::class)
            ->callAction($action, ['value_json_object' => '["success"]'])
            ->assertHasActionErrors(['value_json_object']);

        $this->assertSame(
            [__('admin.system_config.order_status_colors.invalid_object')],
            $component->errors()->get('mountedActions.0.data.value_json_object'),
        );
        $this->assertSame('{"paid":"success"}', $config->refresh()->config_value);

        $component->fillForm(['value_json_object' => '{}'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame('{}', $config->refresh()->config_value);
    }

    public function test_role_templates_stay_hidden_from_the_generic_configuration_list(): void
    {
        $template = $this->config(MerchantRoleProvisioningService::TEMPLATE_CONFIG_KEY, 'security', SystemConfig::TYPE_JSON, '{}');
        $ordinary = $this->config('test.visible', 'security', SystemConfig::TYPE_STRING, 'visible');
        $this->actingAs($this->superAdmin());

        Livewire::test(ListSystemConfigs::class)
            ->set('activeTab', 'group:security')
            ->assertCanSeeTableRecords([$ordinary])
            ->assertCanNotSeeTableRecords([$template]);
    }

    public function test_non_super_admins_cannot_open_the_configuration_list(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => false, 'status' => true]));

        Livewire::test(ListSystemConfigs::class)->assertForbidden();
    }

    public function test_new_configuration_labels_exist_in_both_languages_without_fallback(): void
    {
        foreach (['zh_CN', 'en'] as $locale) {
            foreach ([
                'list_description',
                'all_groups',
                'ungrouped',
                'not_set',
                'search_placeholder',
                'sections.details',
                'boolean_values.true',
                'boolean_values.false',
                'fields.updated_at',
                'actions.edit',
                'payment_link_expiry.helper',
            ] as $key) {
                $this->assertTrue(Lang::has('admin.system_config.'.$key, $locale, false));
            }
        }
    }

    private function config(string $key, ?string $group, string $type, string $value, string $description = 'Configuration description'): SystemConfig
    {
        return SystemConfig::query()->updateOrCreate(['config_key' => $key], [
            'group' => $group,
            'value_type' => $type,
            'config_value' => $value,
            'description' => $description,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create([
            'is_super_admin' => true,
            'merchant_id' => null,
            'status' => true,
        ]);
    }
}
