<?php

namespace App\Filament\Resources\PaymentGroupResource\Pages;

use App\Filament\Resources\PaymentGroupResource;
use App\Models\PaymentGroup;
use App\Models\User;
use App\Services\PaymentGroupMethodService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreatePaymentGroup extends CreateRecord
{
    protected static string $resource = PaymentGroupResource::class;

    /** Filament 在渠道校验前已保存文件，校验失败后仅允许重用本次上传。 */
    #[Locked]
    public ?string $pendingLogoPath = null;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): PaymentGroup
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);
        $members = $data['paymentMethods'] ?? [];
        unset($data['paymentMethods']);

        try {
            if (! is_array($members)) {
                throw ValidationException::withMessages([
                    'paymentMethods' => __('validation.array', ['attribute' => __('admin.payment_group.fields.payment_methods')]),
                ]);
            }

            $group = app(PaymentGroupMethodService::class)->createGroup($actor, PaymentGroupResource::applyLogoChoice($data), $members);
            $this->pendingLogoPath = null;

            return $group;
        } catch (ValidationException $exception) {
            if ($data['logo_choice'] === 'upload') {
                $this->pendingLogoPath = $data['logo_path'];
            }

            $statePath = $this->form->getStatePath();

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [
                    filled($statePath) ? $statePath.'.'.$field : $field => $messages,
                ])->all());
        }
    }
}
