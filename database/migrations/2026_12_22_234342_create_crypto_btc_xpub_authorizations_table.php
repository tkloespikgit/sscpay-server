<?php

use App\Support\BitcoinXpubCheckout;
use Dotenv\Dotenv;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A deployment with cached configuration may no longer have the legacy config file.
        $path = app()->environmentFilePath();
        $read = ! app()->environment('testing') || basename($path) === '.env.testing';
        $file = $read && is_file($path) ? Dotenv::parse(file_get_contents($path)) : [];
        $legacy = static fn (string $name): mixed => Env::get($name, $file[$name] ?? '');
        $checkout = $legacy('SSCPAY_MAINNET_CHECKOUT');
        $assets = config('crypto-mainnet.checkout', $checkout === '' ? [] : array_map('trim', explode(',', (string) $checkout)));
        $scopes = config('crypto-mainnet.btc_xpub_scopes', array_map('trim', explode(',', (string) $legacy('SSCPAY_MAINNET_BTC_XPUB_SCOPES'))));

        if (! Schema::hasTable('crypto_btc_xpub_authorizations')) {
            Schema::create('crypto_btc_xpub_authorizations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
                $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
                $table->string('scope', 110);
                $table->foreignId('granted_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at');
                $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('revoked_at')->nullable();
                $table->index(['payment_method_id', 'revoked_at', 'merchant_id'], 'btc_xpub_method_status_merchant');
            });
        }

        DB::transaction(function () use ($assets, $scopes): void {
            foreach (['btc', 'ltc', 'eth', 'usdt_erc20', 'usdt_trc20'] as $slug) {
                $key = 'crypto.mainnet_merchant_checkout.'.$slug;
                DB::table('system_configs')->insertOrIgnore([
                    'config_key' => $key, 'value_type' => 'boolean', 'group' => 'crypto',
                    'config_value' => ($assets === [] || in_array($slug, $assets, true)) ? 'true' : 'false',
                    'description' => '商户自有钱包收款范围 · '.$slug.'，仍需开启主网及对应资产的收款开关',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                Cache::forget('system_config:'.$key);
            }
            foreach (array_unique($scopes) as $scope) {
                if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.[0-9a-f]{64}$/D', $scope, $parts)) {
                    continue;
                }
                $pair = ['merchant_id' => (int) $parts[1], 'payment_method_id' => (int) $parts[2]];
                // Never reactivate an authorization on a migration retry, including a revoked grant.
                if (! DB::table('crypto_btc_xpub_authorizations')->where($pair)->exists()
                    && BitcoinXpubCheckout::scope($pair['merchant_id'], $pair['payment_method_id']) === $scope) {
                    DB::table('crypto_btc_xpub_authorizations')->insert($pair + ['scope' => $scope, 'created_at' => now()]);
                }
            }
        });
    }

    public function down(): void
    {
        // Retain audit history and operator choices. The older application ignores both.
    }
};
