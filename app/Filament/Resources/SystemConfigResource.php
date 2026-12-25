<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SystemConfigResource\Pages;
use App\Filament\Support\FinanceSecurity;
use App\Filament\Support\SystemConfigForm;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\CryptoRuntimeSettingsService;
use App\Services\DisputeReplyReadService;
use App\Services\MerchantRoleProvisioningService;
use App\Services\PlatformMonitoring\ExternalMonitorProvider;
use App\Services\TelegramNotificationRouter;
use App\Services\TelegramNotificationSettings;
use App\Support\CryptoRuntimeSettings;
use App\Support\CryptoSettings;
use App\Support\OrderStatusColor;
use App\Support\PaymentLinkExpiry;
use App\Support\PlatformMonitoringSettings;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;

/**
 * 系统配置管理（超管专属）：汇率汇损、订单事件同步、付款链接有效期、
 * MFA 强制、通知重试策略等，全部走 system_configs 表。
 *
 * 只提供"编辑"，不提供"新建/删除"——配置项的 key 由 Seeder 统一管理，
 * 后台不应该允许随手加一个野生 config_key，容易和代码里 SystemConfig::get()
 * 读取的 key 对不上，产生"改了后台却不生效"的诡异 bug。
 *
 * 国际化限制：config_key 对应的 description 字段是存在数据库里的
 * （由 SystemConfigSeeder 写入），不是代码里的字符串，这份语言包机制
 * 覆盖不到它——数据库里的文案要翻译，需要另外维护多语言版本的 Seeder
 * 或者做一张 config_translations 表，这里没有实现，仍然会显示 Seeder
 * 写入时用的原始语言。
 */
class SystemConfigResource extends Resource
{
    protected static ?string $model = SystemConfig::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|\UnitEnum|null $navigationGroup = null;

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.platform');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.system_config.nav_label');
    }

    /**
     * 值类型（string/number/json/boolean/image）由 Seeder 统一定好，跟 config_key
     * 一样后台不允许改——改了类型但没同步改代码里读它的方式（get()/getArray()/
     * getBool()），会直接读出脏数据。这里只用它来决定 config_value 该用哪个
     * 控件编辑，参见下面按 value_type 分流出来的这一组 value_* 字段：
     * 编辑页与列表弹框共用 SystemConfigForm 转换 config_value。
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.system_config.sections.details'))->schema([
                TextInput::make('config_key')
                    ->label(__('admin.system_config.fields.config_key'))
                    ->disabled()
                    ->columnSpanFull(),
                TextInput::make('group')
                    ->label(__('admin.system_config.fields.group'))
                    ->formatStateUsing(fn (?string $state): string => static::groupLabel($state))
                    ->disabled(),
                Select::make('value_type')
                    ->label(__('admin.system_config.fields.value_type'))
                    ->options(static::valueTypeOptions())
                    ->disabled(),
                Textarea::make('description')
                    ->label(__('admin.system_config.fields.description'))
                    ->formatStateUsing(fn (?string $state, ?SystemConfig $record): ?string => static::configurationDescription($state, $record))
                    ->rows(3)
                    ->disabled()
                    ->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
            Section::make()->schema([
                TextInput::make('value_string')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->required(fn (?SystemConfig $record): bool => CryptoRuntimeSettings::name($record?->config_key) === null
                        && ! PlatformMonitoringSettings::isPlainPingUrl($record?->config_key)
                        && $record?->config_key !== PlatformMonitoringSettings::TELEGRAM_CHAT_ID)
                    ->helperText(fn (?SystemConfig $record): ?string => match (true) {
                        PlatformMonitoringSettings::isPlainPingUrl($record?->config_key) => __('platform_monitoring.settings.optional_ping_help'),
                        $record?->config_key === PlatformMonitoringSettings::TELEGRAM_CHAT_ID => __('platform_monitoring.settings.telegram_chat_id_help'),
                        default => null,
                    })
                    ->visible(fn (Get $get, ?SystemConfig $record): bool => $get('value_type') === SystemConfig::TYPE_STRING
                        && $record?->config_key !== PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING
                        && ! in_array($record?->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true)),

                Select::make('external_provider')
                    ->label(__('platform_monitoring.settings.external_provider'))
                    ->options(ExternalMonitorProvider::options())
                    ->required()
                    ->live()
                    ->visible(fn (?SystemConfig $record): bool => in_array($record?->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true)),

                TextInput::make('hetrixtools_monitor_id')
                    ->label(__('platform_monitoring.settings.hetrixtools_monitor_id'))
                    ->helperText(__('platform_monitoring.settings.hetrixtools_monitor_id_help'))
                    ->length(32)
                    ->required()
                    ->visible(fn (Get $get, ?SystemConfig $record): bool => in_array($record?->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true)
                        && $get('external_provider') === ExternalMonitorProvider::HetrixTools->value),

                Select::make('value_telegram_group_binding')
                    ->label(__('platform_monitoring.settings.telegram_group_binding'))
                    ->options(PlatformMonitoringSettings::telegramGroupOptions(...))
                    ->searchable()
                    ->placeholder(__('platform_monitoring.settings.telegram_group_binding_manual'))
                    ->helperText(__('platform_monitoring.settings.telegram_group_binding_help'))
                    ->visible(fn (?SystemConfig $record): bool => $record?->config_key === PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING),

                TextInput::make('value_secret')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->password()
                    ->autocomplete('new-password')
                    ->maxLength(4096)
                    ->revealable(fn (?SystemConfig $record): bool => PlatformMonitoringSettings::isExternalToken($record?->config_key))
                    ->copyable(fn (?SystemConfig $record, mixed $state): bool => PlatformMonitoringSettings::isExternalToken($record?->config_key) && filled($state))
                    ->suffixAction(
                        Action::make('generateExternalToken')
                            ->label(__('platform_monitoring.settings.generate_external_token'))
                            ->button()
                            ->visible(fn (?SystemConfig $record): bool => PlatformMonitoringSettings::isExternalToken($record?->config_key))
                            ->authorize(fn (SystemConfig $record): bool => PlatformMonitoringSettings::isExternalToken($record->config_key) && static::canEdit($record))
                            ->action(function (Set $set): void {
                                $set('value_secret', bin2hex(random_bytes(32)));
                                $set('clear_secret', false);
                            }),
                    )
                    ->helperText(fn (?SystemConfig $record): string => __(match ($record?->config_key) {
                        PlatformMonitoringSettings::HEALTHCHECKS_TOKEN => 'platform_monitoring.settings.healthchecks_token_help',
                        PlatformMonitoringSettings::HETRIXTOOLS_TOKEN => 'platform_monitoring.settings.hetrixtools_token_help',
                        PlatformMonitoringSettings::HEALTHCHECKS_API_KEY => 'platform_monitoring.settings.healthchecks_api_key_help',
                        PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN => 'platform_monitoring.settings.telegram_bot_token_help',
                        PlatformMonitoringSettings::OPENAI_API_KEY => 'platform_monitoring.settings.openai_api_key_help',
                        default => 'crypto.settings.secret_help',
                    }))
                    ->visible(fn (?SystemConfig $record): bool => $record?->value_type === SystemConfig::TYPE_SECRET),

                Toggle::make('clear_secret')
                    ->label(__('crypto.settings.clear_secret'))
                    ->default(false)
                    ->visible(fn (?SystemConfig $record): bool => $record?->value_type === SystemConfig::TYPE_SECRET),

                TextInput::make('value_number')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->numeric(fn (?SystemConfig $record): bool => $record?->config_key !== 'crypto.quote_markup_percent')
                    ->inputMode('decimal')
                    ->required(fn (?SystemConfig $record): bool => CryptoRuntimeSettings::name($record?->config_key) === null)
                    ->rules(fn (?SystemConfig $record): array => SystemConfigForm::numberRules($record))
                    ->helperText(fn (?SystemConfig $record): ?string => match ($record?->config_key) {
                        PaymentMethod::MAX_FAILED_TIMES_CONFIG_KEY => __('admin.system_config.max_failed_times.helper'),
                        PaymentLinkExpiry::CONFIG_KEY => __('admin.system_config.payment_link_expiry.helper'),
                        'logistics_tracking.stale_days' => __('admin.system_config.logistics_anomaly.stale_days_helper'),
                        'logistics_tracking.no_delivery_days' => __('admin.system_config.logistics_anomaly.no_delivery_days_helper'),
                        default => null,
                    })
                    ->visible(fn (Get $get) => $get('value_type') === SystemConfig::TYPE_NUMBER),

                Repeater::make('value_json')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->simple(TextInput::make('value')->required())
                    ->addActionLabel(__('admin.system_config.actions.add_item'))
                    ->visible(fn (Get $get, ?SystemConfig $record): bool => $get('value_type') === SystemConfig::TYPE_JSON
                        && $record?->config_key !== OrderStatusColor::CONFIG_KEY && ! CryptoSettings::isObjectKey($record?->config_key)),

                Textarea::make('value_json_object')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->helperText(fn (?SystemConfig $record): string => CryptoSettings::isObjectKey($record?->config_key)
                        ? __('crypto.settings.overrides_help') : __('admin.system_config.order_status_colors.helper'))
                    ->rows(18)
                    ->required()
                    ->visible(fn (?SystemConfig $record): bool => $record?->config_key === OrderStatusColor::CONFIG_KEY || CryptoSettings::isObjectKey($record?->config_key)),

                Toggle::make('value_boolean')
                    ->label(fn (?SystemConfig $record): string => $record?->config_key === PlatformMonitoringSettings::ENABLED
                        ? __('platform_monitoring.settings.switch_label')
                        : __('admin.system_config.fields.config_value'))
                    ->live(condition: fn (?SystemConfig $record): bool => $record?->config_key === PlatformMonitoringSettings::ENABLED
                        || CryptoRuntimeSettings::name($record?->config_key) !== null)
                    ->helperText(fn (?SystemConfig $record, ?bool $state): ?string => $record?->config_key === PlatformMonitoringSettings::ENABLED
                        ? __('platform_monitoring.settings.'.($state ? 'switch_on' : 'switch_off'))
                        : null)
                    ->visible(fn (Get $get) => $get('value_type') === SystemConfig::TYPE_BOOLEAN),

                FinanceSecurity::codeField()
                    ->visible(fn (?SystemConfig $record, Get $get): bool => CryptoRuntimeSettings::requiresVerification($record, (bool) $get('value_boolean'))),

                FileUpload::make('value_image')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->image()
                    ->disk('public')
                    ->directory('system-configs')
                    ->required()
                    ->visible(fn (Get $get) => $get('value_type') === SystemConfig::TYPE_IMAGE),
            ])->heading(fn (?SystemConfig $record): string => $record?->config_key === PlatformMonitoringSettings::ENABLED
                ? __('platform_monitoring.settings.switch_section')
                : __('admin.system_config.fields.config_value'))->columnSpanFull(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected static function valueTypeOptions(): array
    {
        return collect(SystemConfig::VALUE_TYPES)
            ->mapWithKeys(fn (string $type) => [$type => __('admin.system_config.value_types.'.$type)])
            ->all();
    }

    private static function configurationDescription(?string $description, ?SystemConfig $record): ?string
    {
        $queue = array_search($record?->config_key, PlatformMonitoringSettings::QUEUE_PING_URLS, true);
        if ($queue !== false) {
            return __('platform_monitoring.settings.queue_ping_url', ['queue' => $queue]);
        }
        $monitor = array_search($record?->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true);
        if ($monitor !== false) {
            return __('platform_monitoring.settings.provider_description', ['monitor' => __('platform_monitoring.monitors.'.$monitor)]);
        }
        $crypto = CryptoRuntimeSettings::name($record?->config_key);

        return match ($record?->config_key) {
            PlatformMonitoringSettings::ENABLED => __('platform_monitoring.settings.enabled'),
            PlatformMonitoringSettings::SCHEDULER_PING_URL => __('platform_monitoring.settings.scheduler_ping_url'),
            PlatformMonitoringSettings::PIPELINE_PING_URLS['collector'] => __('platform_monitoring.settings.collector_ping_url'),
            PlatformMonitoringSettings::PIPELINE_PING_URLS['ops-delivery'] => __('platform_monitoring.settings.ops_delivery_ping_url'),
            PlatformMonitoringSettings::HEALTHCHECKS_TOKEN => __('platform_monitoring.settings.healthchecks_token'),
            PlatformMonitoringSettings::HETRIXTOOLS_TOKEN => __('platform_monitoring.settings.hetrixtools_token'),
            PlatformMonitoringSettings::HEALTHCHECKS_API_KEY => __('platform_monitoring.settings.healthchecks_api_key'),
            PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN => __('platform_monitoring.settings.telegram_bot_token'),
            PlatformMonitoringSettings::TELEGRAM_CHAT_ID => __('platform_monitoring.settings.telegram_chat_id'),
            PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING => __('platform_monitoring.settings.telegram_group_binding'),
            PlatformMonitoringSettings::OPENAI_API_KEY => __('platform_monitoring.settings.openai_api_key'),
            PlatformMonitoringSettings::OPENAI_MODEL => __('platform_monitoring.settings.openai_model'),
            default => $crypto !== null ? __('crypto.settings.runtime')[$crypto] : $description,
        };
    }

    public static function groupLabel(?string $group): string
    {
        if (blank($group)) {
            return __('admin.system_config.ungrouped');
        }

        $key = 'admin.system_config.groups.'.$group;

        return Lang::has($key) ? __($key) : $group;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('config_key')
                    ->label(__('admin.system_config.fields.config_key'))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('group')
                    ->label(__('admin.system_config.fields.group'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => static::groupLabel($state))
                    ->placeholder(__('admin.system_config.ungrouped')),
                TextColumn::make('config_value')
                    ->label(__('admin.system_config.fields.config_value'))
                    ->state(fn (SystemConfig $record): ?string => $record->value_type === SystemConfig::TYPE_SECRET
                        ? (filled($record->getRawOriginal('secret_value')) ? __('crypto.settings.secret_set') : null)
                        : $record->config_value)
                    ->formatStateUsing(fn (?string $state, SystemConfig $record): ?string => match (true) {
                        $record->config_key === PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING && filled($state) => PlatformMonitoringSettings::telegramGroupOptions()[$state] ?? __('platform_monitoring.settings.invalid_telegram_group_binding'),
                        in_array($record->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true) => ExternalMonitorProvider::options()[PlatformMonitoringSettings::decodeExternalBinding($state)['provider']->value],
                        $record->value_type === SystemConfig::TYPE_BOOLEAN => __('admin.system_config.boolean_values.'.(filter_var($state, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false')),
                        default => $state,
                    })
                    ->badge(fn (SystemConfig $record): bool => $record->value_type === SystemConfig::TYPE_BOOLEAN)
                    ->color(fn (SystemConfig $record): string => $record->value_type === SystemConfig::TYPE_BOOLEAN
                        && filter_var($record->config_value, FILTER_VALIDATE_BOOLEAN) ? 'success' : 'gray')
                    ->limit(100)
                    ->wrap()
                    ->placeholder(__('admin.system_config.not_set')),
                TextColumn::make('description')
                    ->label(__('admin.system_config.fields.description'))
                    ->state(fn (SystemConfig $record): ?string => static::configurationDescription($record->description, $record))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('value_type')
                    ->label(__('admin.system_config.fields.value_type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('admin.system_config.value_types.'.$state))
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label(__('admin.system_config.fields.updated_at'))
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('group')->label(__('admin.system_config.fields.group'))
                    ->options(fn (): array => static::getEloquentQuery()
                        ->select('group')->distinct()->orderBy('group')->pluck('group')
                        ->mapWithKeys(fn (?string $group): array => [($group === null ? 'ungrouped' : 'group:'.$group) => static::groupLabel($group)])
                        ->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'ungrouped' => $query->whereNull('group'),
                        default => $query->where('group', str($data['value'])->after('group:')->toString()),
                    }),
                SelectFilter::make('value_type')->label(__('admin.system_config.fields.value_type'))
                    ->options(__('admin.system_config.value_types')),
            ])
            ->recordActions([
                EditAction::make()
                    ->modal()
                    ->modalHeading(__('admin.system_config.actions.edit'))
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->mutateRecordDataUsing(fn (array $data, SystemConfig $record): array => SystemConfigForm::fill($data, $record))
                    ->mutateDataUsing(fn (array $data, SystemConfig $record, EditAction $action): array => SystemConfigForm::save(
                        $data,
                        $record,
                        'mountedActions.'.$action->getNestingIndex().'.data',
                    ))
                    ->using(fn (SystemConfig $record, array $data, EditAction $action, CryptoRuntimeSettingsService $settings): SystemConfig => $settings->save(
                        auth()->user(), $record, $data, 'mountedActions.'.$action->getNestingIndex().'.data',
                    )),
            ])
            ->recordUrl(null)
            ->recordAction('edit')
            ->searchPlaceholder(__('admin.system_config.search_placeholder'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('group')->orderBy('config_key'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSystemConfigs::route('/'),
            'edit' => Pages\EditSystemConfig::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        // 角色模板必须经专用页面保存，确保配置与各商户权限一同更新。
        return parent::getEloquentQuery()
            ->whereNotIn('config_key', [
                MerchantRoleProvisioningService::TEMPLATE_CONFIG_KEY,
                TelegramNotificationRouter::CONFIG_KEY,
                TelegramNotificationSettings::CONFIG_KEY,
                DisputeReplyReadService::BASELINE_CONFIG_KEY,
                PlatformMonitoringSettings::BACKUP_PING_URL,
                PlatformMonitoringSettings::HEALTHCHECKS_PAUSE_STATE,
            ]);
    }

    public static function canViewAny(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->status && $actor->is_super_admin && $actor->merchant_id === null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny() && ! in_array($record->config_key, [
            DisputeReplyReadService::BASELINE_CONFIG_KEY,
            PlatformMonitoringSettings::BACKUP_PING_URL,
            PlatformMonitoringSettings::HEALTHCHECKS_PAUSE_STATE,
        ], true);
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }
}
