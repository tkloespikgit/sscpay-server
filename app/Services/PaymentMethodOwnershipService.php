<?php

namespace App\Services;

use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentMethodOwnershipService
{
    public function changeOwner(PaymentMethod $paymentMethod, User $operator, int $ownerId): PaymentMethod
    {
        return DB::transaction(function () use ($paymentMethod, $operator, $ownerId): PaymentMethod {
            $operator = User::query()->sharedLock()->find($operator->getKey());

            if (! $operator?->is_super_admin || ! $operator->status) {
                throw new AuthorizationException;
            }

            $record = PaymentMethod::query()
                ->withoutGlobalScope(MerchantScope::class)
                ->lockForUpdate()
                ->findOrFail($paymentMethod->getKey());

            if (! $record->isSystemLevel()) {
                throw new AuthorizationException;
            }

            $owner = User::query()
                ->whereNull('merchant_id')
                ->where('status', true)
                ->sharedLock()
                ->find($ownerId);

            if (! $owner) {
                throw ValidationException::withMessages([
                    'owner_id' => __('admin.payment_method.validation.owner_invalid'),
                ]);
            }

            $record->owner()->associate($owner);

            $conflicts = $record->assignedMerchants()
                ->withTrashed()
                ->orderBy('merchants.id')
                ->sharedLock()
                ->get(['merchants.id', 'merchants.name', 'merchants.owner_id'])
                ->groupBy('owner_id')
                ->reject(fn (Collection $merchants): bool => $record->canAssignToMerchant($merchants->first()))
                ->collapse();

            if ($conflicts->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'owner_id' => __('admin.payment_method.validation.owner_assignment_conflict', [
                        'merchants' => $conflicts->map(fn (Merchant $merchant): string => "{$merchant->name} (#{$merchant->id})")->implode(', '),
                    ]),
                ]);
            }

            $record->save();

            return $record;
        }, 3);
    }
}
