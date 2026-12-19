<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Filament\Support\FinanceSecurity;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class CryptoWalletImportService
{
    public const MAX_PREFIX_LENGTH = 24;

    private const BINDING_VERSION = 1;

    public function __construct(
        private CryptoWalletPackageService $packages,
        private CryptoPaymentConfigurationService $configuration,
    ) {}

    public static function allowed(?User $actor): bool
    {
        return $actor?->status && $actor->can(Permissions::PAYMENT_METHODS_MANAGE)
            && $actor->can(Permissions::CRYPTO_WALLET_IMPORT);
    }

    /** @return array{json: string, templates: array<string,int>} */
    public function preview(User $actor, #[SensitiveParameter] string $json): array
    {
        if (! self::allowed($actor->fresh())) {
            throw new AuthorizationException;
        }

        try {
            $package = $this->packages->parse($json);
        } catch (ValidationException $exception) {
            $this->audit($actor, null, null, 'invalid_package', []);
            throw $exception;
        }

        return ['json' => $json, 'templates' => $this->templates($package)];
    }

    /**
     * @param  array{json: string, templates: array<string,int>}  $preview  Server-locked Livewire state
     * @param  array<string,mixed>  $data
     * @return list<array{template_tag:string,source_fingerprint:string,payment_method_id:int,binding_version:int,status:string}>
     */
    public function import(User $operator, #[SensitiveParameter] array $preview, #[SensitiveParameter] array $data): array
    {
        $package = $scope = null;
        $sources = [];
        try {
            return DB::transaction(function () use ($operator, $preview, $data, &$package, &$scope, &$sources): array {
                $actor = User::query()->lockForUpdate()->find($operator->getKey());
                if (! self::allowed($actor)) {
                    throw new AuthorizationException;
                }

                $package = $this->packages->parse($preview['json'] ?? '', lockTemplates: true);
                if ($this->templates($package) !== ($preview['templates'] ?? null)) {
                    throw ValidationException::withMessages(['package' => __('wallet_package.template')]);
                }

                $options = $this->options($actor, $data, array_keys($preview['templates']));
                $entries = array_filter($package['entries'], fn (array $entry): bool => in_array($entry['template_tag'], $options['selected'], true));
                $sources = array_values(array_map(fn (array $entry): array => Arr::only($entry, ['template_tag', 'source_fingerprint']), $entries));
                $merchantId = $this->merchantId($actor, $options['merchant_id']);
                $scope = $merchantId === null ? 'user:'.$actor->id : 'merchant:'.$merchantId;
                FinanceSecurity::assertVerified($actor, $options['mfa_code']);

                // All mainnet imports hold the same five template locks. A current read also sees a
                // competing import that committed after this transaction established its snapshot.
                if ($package['environment'] === 'mainnet' && DB::table('crypto_wallet_bindings')
                    ->whereIn('source_fingerprint', array_column($package['entries'], 'source_fingerprint'))
                    ->where('ownership_scope', '!=', $scope)->lockForUpdate()->first(['id'])) {
                    throw ValidationException::withMessages(['selected' => __('wallet_import.unavailable', ['tag' => $options['selected'][0]])]);
                }

                $results = [];
                foreach ($entries as $entry) {
                    $results[] = $this->bind($actor, $merchantId, $scope, $package['environment'], $entry, $options);
                }

                $this->audit($actor, $scope, $package, 'completed', $results);

                return $results;
            });
        } catch (AuthorizationException|BalanceOperationException|ValidationException|QueryException $exception) {
            $result = match (true) {
                $exception instanceof AuthorizationException => 'forbidden',
                $exception instanceof BalanceOperationException => 'mfa_failed',
                $exception instanceof QueryException => 'write_failed',
                default => 'rejected',
            };
            $this->audit($operator, $scope, $package, $result, $sources);
            if ($exception instanceof BalanceOperationException) {
                throw ValidationException::withMessages(['mfa_code' => $exception->getMessage()]);
            }
            if ($exception instanceof QueryException) {
                throw ValidationException::withMessages(['selected' => __('wallet_import.write_failed')]);
            }

            throw $exception;
        }
    }

    /** @param array<string,mixed> $package
     * @return array<string,int>
     */
    private function templates(array $package): array
    {
        return array_column($package['entries'], 'config_map_id', 'template_tag');
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  list<string>  $tags
     * @return array<string,mixed>
     */
    private function options(User $actor, #[SensitiveParameter] array $data, array $tags): array
    {
        $amount = ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'];
        $rules = [
            'selected' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'selected.*' => ['string', 'distinct:strict', Rule::in($tags)],
            'merchant_id' => ['required', 'regex:/\A(system|[1-9][0-9]{0,17})\z/'],
            'prefix' => ['required', 'string', 'max:'.self::MAX_PREFIX_LENGTH],
            'max_amount_per_transaction' => $amount,
            'mfa_code' => ['required', 'string', 'digits:6'],
        ];
        if ($actor->isPlatformStaff()) {
            $rules['fee_percent'] = ['sometimes', 'numeric', 'decimal:0,4', 'min:0', 'max:'.PaymentMethod::maxFeePercent('crypto')];
            $rules['fee_fixed'] = $amount;
        }

        return Validator::make($data, $rules)->validate();
    }

    private function merchantId(User $actor, string|int $target): ?int
    {
        if ($target === 'system') {
            if (! $actor->isPlatformStaff()) {
                throw new AuthorizationException;
            }

            return null;
        }

        $query = Merchant::query()->whereKey($target)->where('status', true);
        if ($actor->isMerchantManager()) {
            $query->where('owner_id', $actor->id);
        } elseif (! $actor->is_super_admin) {
            $query->whereKey($actor->merchant_id);
        }
        $merchant = $query->lockForUpdate()->first();
        if (! $merchant) {
            throw new AuthorizationException;
        }

        return $merchant->id;
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $options
     * @return array{template_tag:string,source_fingerprint:string,payment_method_id:int,binding_version:int,status:string}
     */
    private function bind(User $actor, ?int $merchantId, string $scope, string $environment, array $entry, #[SensitiveParameter] array $options): array
    {
        $tag = $entry['template_tag'];
        $source = Arr::only($entry, ['template_tag', 'source_fingerprint']);
        $identity = $source + ['ownership_scope' => $scope, 'environment' => $environment];
        $binding = DB::table('crypto_wallet_bindings')->where($identity)->lockForUpdate()->first();
        $config = $entry['config'];
        if ($config['network'] === 'ethereum-sepolia' && isset($config['contract_address'])) {
            $config['contract_address'] = strtolower($config['contract_address']);
        }
        ksort($config);
        $configHash = hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
        if ($binding) {
            $method = PaymentMethod::query()->where('merchant_id', $merchantId)
                ->when($merchantId === null, fn ($query) => $query->where('owner_id', $actor->id))
                ->lockForUpdate()->find($binding->payment_method_id);
            if (! $method || ! $method->canBeManagedBy($actor)) {
                throw ValidationException::withMessages(['selected' => __('wallet_import.unavailable', ['tag' => $tag])]);
            }
            $difference = match (true) {
                $binding->config_map_id !== $entry['config_map_id'], $method->config_map_id !== $binding->config_map_id => __('admin.payment_method.fields.config_map'),
                $binding->script !== $entry['script'], $binding->path !== $entry['path'], $binding->binding_version !== self::BINDING_VERSION => __('wallet_import.branch'),
                ($method->config['contract_address'] ?? null) !== ($config['contract_address'] ?? null) => __('crypto.config.contract_address'),
                $binding->config_hash !== $configHash, collect($method->config)->sortKeys()->all() !== $config => __('wallet_import.package'),
                default => null,
            };
            if ($difference !== null) {
                throw ValidationException::withMessages(['selected' => __('wallet_import.changed', ['tag' => $tag, 'field' => $difference])]);
            }

            return $source + ['payment_method_id' => $method->id, 'binding_version' => $binding->binding_version, 'status' => 'existing'];
        }

        $method = new PaymentMethod($this->configuration->validate([
            'payment_type' => 'crypto',
            'config_map_id' => $entry['config_map_id'],
            'config' => $config,
            'merchant_id' => $merchantId,
            'method_name' => trim($options['prefix']).' · '.$config['asset'].' · '.$config['network'],
            'method_code' => $tag.'_'.Str::lower(Str::random(16)),
            'is_active' => false,
        ] + Arr::only($options, ['max_amount_per_transaction', 'fee_percent', 'fee_fixed'])));
        $method->owner_id = $merchantId === null ? $actor->id : null;
        $method->saveOrFail();
        DB::table('crypto_wallet_bindings')->insert($identity + [
            'payment_method_id' => $method->id,
            'config_map_id' => $entry['config_map_id'],
            'config_hash' => $configHash,
            'path' => $entry['path'],
            'script' => $entry['script'],
            'binding_version' => self::BINDING_VERSION,
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);

        return $source + ['payment_method_id' => $method->id, 'binding_version' => self::BINDING_VERSION, 'status' => 'created'];
    }

    /**
     * @param  array<string,mixed>|null  $package
     * @param  list<array<string,mixed>>  $entries
     */
    private function audit(User $actor, ?string $scope, ?array $package, string $result, array $entries): void
    {
        DB::table('crypto_wallet_imports')->insert([
            'actor_id' => $actor->id,
            'ownership_scope' => $scope,
            'package_version' => $package['package_version'] ?? null,
            'environment' => $package['environment'] ?? null,
            'result' => $result,
            'entries' => json_encode($entries, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
