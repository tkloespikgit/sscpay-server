<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Resolve membership under the owner, method and wallet locks held by channelScope(). */
final class CryptoWalletChannelService
{
    /**
     * @param  array<string,mixed>  $scope
     * @return array<int,int> merchant ID => current assignment ID
     */
    public function assignments(array $scope, int $actorId, ?int $merchantId = null): array
    {
        $owner = User::query()->whereKey($actorId)->where('status', true)->sharedLock()->first();
        if (! $owner || $scope['binding']['merchant_id'] !== 'channel' || $scope['binding']['owner'] !== 'user:'.$owner->id) {
            throw ValidationException::withMessages(['ref' => __('wallet_access.invalid')]);
        }

        return PaymentMethodMerchantAssignmentService::eligibleMerchants($owner->id, $owner)
            ->join('merchant_payment_methods as p', 'p.merchant_id', '=', 'merchants.id')
            ->where('p.payment_method_id', $scope['binding']['method_id'])
            ->when($merchantId !== null, fn ($query) => $query->where('p.merchant_id', $merchantId))
            ->orderBy('p.merchant_id')->sharedLock()->pluck('p.id', 'p.merchant_id')->all();
    }

    /**
     * The caller supplies an opaque reference only. Resolve the tenant from the
     * channel projection and require that the very same assignment still exists.
     *
     * @param  array<string,mixed>  $scope
     * @return array<string,mixed>
     */
    public function forAddress(array $scope, int $actorId, string $reference): array
    {
        $row = DB::table('crypto_wallet_changes')->where('binding_id', $scope['id'])
            ->where('address_ref', $reference)->whereNotNull('channel_assignment_id')
            ->first(['merchant_id', 'channel_assignment_id']);
        if (! $row || ($this->assignments($scope, $actorId, $row->merchant_id)[$row->merchant_id] ?? null) !== $row->channel_assignment_id) {
            throw ValidationException::withMessages(['ref' => __('wallet_access.invalid')]);
        }

        return $this->projection($scope, $row->merchant_id, $row->channel_assignment_id);
    }

    /**
     * @param  array<string,mixed>  $scope
     * @return array<string,mixed>
     */
    public function projection(array $scope, int $merchantId, int $assignmentId): array
    {
        unset($scope['assignments']);
        $scope['binding']['merchant_id'] = (string) $merchantId;
        $scope['assignment_id'] = $assignmentId;
        $scope['channel'] = true;

        return $scope;
    }
}
