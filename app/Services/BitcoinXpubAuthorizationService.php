<?php

namespace App\Services;

use App\Filament\Support\FinanceSecurity;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Support\BitcoinXpubCheckout;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class BitcoinXpubAuthorizationService
{
    public function setEnabled(User $actor, PaymentMethod $method, int $merchantId, bool $enabled, #[SensitiveParameter] string $code): void
    {
        DB::transaction(function () use ($actor, $method, $merchantId, $enabled, $code): void {
            $operator = User::query()->lockForUpdate()->find($actor->getKey());
            if (! $operator?->status || ! $operator->is_super_admin || $operator->merchant_id !== null) {
                throw new AuthorizationException;
            }
            FinanceSecurity::assertVerified($operator, $code);
            $channel = PaymentMethod::query()->lockForUpdate()->findOrFail($method->getKey());
            $pair = ['payment_method_id' => $channel->id, 'merchant_id' => $merchantId];
            $current = DB::table('crypto_btc_xpub_authorizations')->where($pair)->whereNull('revoked_at')->lockForUpdate()->first();
            $scope = $enabled ? BitcoinXpubCheckout::scope($merchantId, $channel->id) : null;
            if ($enabled && $scope === null) {
                throw ValidationException::withMessages(['merchant_id' => __('crypto.xpub.invalid')]);
            }
            if ($current?->scope === $scope) {
                return;
            }
            if ($current) {
                DB::table('crypto_btc_xpub_authorizations')->where('id', $current->id)
                    ->update(['revoked_by' => $operator->id, 'revoked_at' => now()]);
            }
            if ($enabled) {
                DB::table('crypto_btc_xpub_authorizations')->insert($pair + [
                    'scope' => $scope, 'granted_by' => $operator->id, 'created_at' => now(),
                ]);
            }
        });
    }
}
