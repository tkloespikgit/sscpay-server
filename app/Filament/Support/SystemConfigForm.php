<?php

namespace App\Filament\Support;

use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Services\PlatformMonitoring\ExternalMonitorProvider;
use App\Support\CryptoRuntimeSettings;
use App\Support\CryptoSettings;
use App\Support\OrderStatusColor;
use App\Support\PaymentLinkExpiry;
use App\Support\PlatformMonitoringSettings;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

class SystemConfigForm
{
    public static function fill(array $data, SystemConfig $record): array
    {
        unset($data['secret_value']);
        if ($record->config_key === PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING) {
            return [...$data, 'value_telegram_group_binding' => $record->config_value];
        }

        if (in_array($record->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true)) {
            $binding = PlatformMonitoringSettings::decodeExternalBinding($record->config_value);

            return [...$data, 'external_provider' => $binding['provider']->value, 'hetrixtools_monitor_id' => $binding['monitor_id']];
        }

        if ($record->value_type === SystemConfig::TYPE_SECRET) {
            unset($data['config_value']);

            return [...$data, 'value_secret' => null, 'clear_secret' => false];
        }
        if ($record->config_key === OrderStatusColor::CONFIG_KEY || CryptoSettings::isObjectKey($record->config_key)) {
            $raw = $data['config_value'] ?? '{}';
            $decoded = json_decode($raw);
            $data['value_json_object'] = $decoded instanceof stdClass
                ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : $raw;

            return $data;
        }

        $type = $record->value_type;

        $data['value_'.$type] = match ($type) {
            SystemConfig::TYPE_BOOLEAN => filter_var($data['config_value'] ?? false, FILTER_VALIDATE_BOOLEAN),
            SystemConfig::TYPE_JSON => json_decode($data['config_value'] ?? '', true) ?? [],
            default => $data['config_value'] ?? null,
        };

        return $data;
    }

    /**
     * JSON 列表中的数字文本恢复为数值，只写入当前配置的值。
     *
     * @return array{config_value?: string, secret_value?: ?string, mfa_code?: ?string}
     */
    public static function save(#[\SensitiveParameter] array $data, SystemConfig $record, string $statePath = 'data'): array
    {
        if ($record->config_key === PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING) {
            $binding = $data['value_telegram_group_binding'] ?? '';
            if ($binding !== '' && (! is_string($binding) || ! PlatformMonitoringSettings::telegramGroupBinding($binding))) {
                throw ValidationException::withMessages([
                    $statePath.'.value_telegram_group_binding' => __('platform_monitoring.settings.invalid_telegram_group_binding'),
                ]);
            }

            return ['config_value' => $binding];
        }

        if (in_array($record->config_key, PlatformMonitoringSettings::EXTERNAL_PROVIDERS, true)) {
            $provider = $data['external_provider'] ?? null;
            $id = $provider === ExternalMonitorProvider::HetrixTools->value ? ($data['hetrixtools_monitor_id'] ?? null) : null;
            $providerField = $statePath.'.external_provider';
            $idField = $statePath.'.hetrixtools_monitor_id';
            $input = [];
            Arr::set($input, $providerField, $provider);
            Arr::set($input, $idField, $id);
            Validator::make($input, [
                $providerField => ['required', Rule::enum(ExternalMonitorProvider::class)],
                $idField => [Rule::requiredIf($provider === ExternalMonitorProvider::HetrixTools->value), 'nullable', 'string', 'regex:'.PlatformMonitoringSettings::HETRIXTOOLS_MONITOR_ID_PATTERN],
            ])->validate();
            if ($id !== null) {
                $otherBindings = SystemConfig::query()->whereIn('config_key', PlatformMonitoringSettings::EXTERNAL_PROVIDERS)
                    ->where('config_key', '!=', $record->config_key)->pluck('config_value');
                if ($otherBindings->contains(fn (?string $value): bool => PlatformMonitoringSettings::decodeExternalBinding($value)['monitor_id'] === $id)) {
                    throw ValidationException::withMessages([$idField => __('platform_monitoring.settings.duplicate_monitor_id')]);
                }
            }

            return ['config_value' => json_encode(['provider' => $provider, 'monitor_id' => $id], JSON_THROW_ON_ERROR)];
        }

        if ($record->value_type === SystemConfig::TYPE_SECRET) {
            if ($data['clear_secret'] ?? false) {
                return ['secret_value' => null];
            }

            $secret = $data['value_secret'] ?? null;
            if (! filled($secret)) {
                return [];
            }
            if (PlatformMonitoringSettings::isExternalToken($record->config_key)) {
                $field = $statePath.'.value_secret';
                $input = [];
                Arr::set($input, $field, $secret);
                Validator::make($input, [$field => [
                    'bail', 'string', 'min:'.PlatformMonitoringSettings::TOKEN_MIN_LENGTH, 'max:4096',
                    'regex:#\A[A-Za-z0-9._~+/-]+=*\z#',
                ]], [
                    $field.'.regex' => __('platform_monitoring.settings.invalid_external_token'),
                ])->validate();
            } elseif ($record->config_key === PlatformMonitoringSettings::HEALTHCHECKS_API_KEY) {
                $field = $statePath.'.value_secret';
                $input = [];
                Arr::set($input, $field, $secret);
                Validator::make($input, [$field => ['string', 'max:256', 'regex:#\A[A-Za-z0-9_-]+\z#']])->validate();
            } elseif ($record->config_key === PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN) {
                $field = $statePath.'.value_secret';
                $input = [];
                Arr::set($input, $field, $secret);
                Validator::make($input, [$field => ['string', 'regex:#\A[0-9]+:[A-Za-z0-9_-]+\z#']], [
                    $field.'.regex' => __('platform_monitoring.settings.invalid_telegram_bot_token'),
                ])->validate();
            } elseif ($record->config_key === PlatformMonitoringSettings::OPENAI_API_KEY) {
                $field = $statePath.'.value_secret';
                $input = [];
                Arr::set($input, $field, $secret);
                Validator::make($input, [$field => ['string', 'max:4096', 'regex:#\Ask-[A-Za-z0-9_-]+\z#']], [
                    $field.'.regex' => __('platform_monitoring.settings.invalid_openai_api_key'),
                ])->validate();
            }

            return ['secret_value' => $secret];
        }
        if (CryptoSettings::isObjectKey($record->config_key)) {
            return ['config_value' => CryptoSettings::validatedObject($data['value_json_object'] ?? null, $statePath)];
        }
        $type = $record->value_type;
        $value = $data['value_'.$type] ?? null;
        if (PlatformMonitoringSettings::isPlainPingUrl($record->config_key)) {
            $field = $statePath.'.value_string';
            $input = [];
            Arr::set($input, $field, $value);
            $queue = in_array($record->config_key, PlatformMonitoringSettings::QUEUE_PING_URLS, true);
            $pattern = $queue ? ExternalMonitorProvider::Healthchecks->heartbeatPattern() : ExternalMonitorProvider::supportedHeartbeatPattern();
            Validator::make($input, [$field => ['nullable', 'string', 'regex:'.$pattern]], [
                $field.'.regex' => __('platform_monitoring.settings.'.($queue ? 'invalid_ping_url' : 'invalid_provider_ping_url')),
            ])->validate();
        } elseif ($record->config_key === PlatformMonitoringSettings::TELEGRAM_CHAT_ID) {
            $field = $statePath.'.value_string';
            $input = [];
            Arr::set($input, $field, $value);
            Validator::make($input, [$field => ['nullable', 'string', 'regex:#\A-[1-9][0-9]{0,18}\z#']], [
                $field.'.regex' => __('platform_monitoring.settings.invalid_telegram_chat_id'),
            ])->validate();
        } elseif ($record->config_key === PlatformMonitoringSettings::OPENAI_MODEL) {
            $field = $statePath.'.value_string';
            $input = [];
            Arr::set($input, $field, $value);
            Validator::make($input, [$field => ['required', 'string', 'max:128', 'regex:#\A[A-Za-z0-9][A-Za-z0-9._:-]*\z#']], [
                $field.'.regex' => __('platform_monitoring.settings.invalid_openai_model'),
            ])->validate();
        }

        $numberRules = static::numberRules($record);

        if ($numberRules !== []) {
            $field = $statePath.'.value_number';
            $validationData = [];
            Arr::set($validationData, $field, $value);

            Validator::make($validationData, [
                $field => [CryptoRuntimeSettings::name($record->config_key) !== null ? 'nullable' : 'required', ...$numberRules],
            ])->validate();
        }

        return [
            ...Arr::only($data, ['mfa_code']),
            'config_value' => $record->config_key === OrderStatusColor::CONFIG_KEY
                ? static::validatedOrderStatusColors($data['value_json_object'] ?? null, $statePath)
                : match ($type) {
                    SystemConfig::TYPE_BOOLEAN => $value ? 'true' : 'false',
                    SystemConfig::TYPE_JSON => json_encode(array_map(
                        fn ($item) => is_numeric($item) ? $item + 0 : $item,
                        (array) $value
                    )),
                    default => (string) $value,
                },
        ];
    }

    /**
     * @return list<string>
     */
    public static function numberRules(?SystemConfig $record): array
    {
        if (str_starts_with($record?->config_key ?? '', 'crypto.')) {
            return CryptoSettings::numberRules($record->config_key);
        }

        return match ($record?->config_key) {
            PaymentMethod::MAX_FAILED_TIMES_CONFIG_KEY => ['integer', 'min:1', 'max:4294967295'],
            PaymentLinkExpiry::CONFIG_KEY => ['integer', 'min:0'],
            'logistics_tracking.stale_days', 'logistics_tracking.no_delivery_days' => ['integer', 'min:1', 'max:3650'],
            default => [],
        };
    }

    protected static function validatedOrderStatusColors(mixed $value, string $statePath): string
    {
        $field = $statePath.'.value_json_object';
        $validationData = [];
        Arr::set($validationData, $field, $value);

        Validator::make($validationData, [
            $field => [
                'bail',
                'required',
                'string',
                'json',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $colors = json_decode($value);

                    if (! $colors instanceof stdClass) {
                        $fail(__('admin.system_config.order_status_colors.invalid_object'));

                        return;
                    }

                    foreach (get_object_vars($colors) as $status => $color) {
                        if (! array_key_exists($status, OrderStatusColor::DEFAULT_COLORS)) {
                            $fail(__('admin.system_config.order_status_colors.unknown_status', ['status' => $status]));

                            return;
                        }

                        if (! is_string($color) || ! in_array($color, OrderStatusColor::ALLOWED_COLORS, true)) {
                            $fail(__('admin.system_config.order_status_colors.invalid_color', [
                                'status' => $status,
                                'colors' => implode(', ', OrderStatusColor::ALLOWED_COLORS),
                            ]));

                            return;
                        }
                    }
                },
            ],
        ], [
            $field.'.json' => __('admin.system_config.order_status_colors.invalid_object'),
        ])->validate();

        return json_encode(json_decode($value), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
