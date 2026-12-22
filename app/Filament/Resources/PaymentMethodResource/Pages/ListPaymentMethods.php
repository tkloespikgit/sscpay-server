<?php

namespace App\Filament\Resources\PaymentMethodResource\Pages;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Support\HasOrderHeaderFilters;
use App\Filament\Support\ImportWalletAction;
use App\Filament\Support\WalletAccessAction;
use App\Models\Merchant;
use App\Models\User;
use App\Services\CryptoWalletImportService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use SensitiveParameter;

class ListPaymentMethods extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = PaymentMethodResource::class;

    /** @return array<string,Tab> */
    public function getTabs(): array
    {
        return [
            'fiat' => Tab::make(__('crypto.methods.fiat'))->icon('heroicon-o-banknotes'),
            'crypto' => Tab::make(__('crypto.methods.crypto'))->icon('heroicon-o-wallet'),
        ];
    }

    public function isCryptoTab(): bool
    {
        return $this->activeTab === 'crypto';
    }

    public function updatedActiveTab(): void
    {
        $this->tableSearch = '';
        $this->tableSort = null;
        $this->tableColumns = [];
        $this->cachedDefaultTableColumnState = null;
        $this->resetTable();
    }

    public function getTableColumnsSessionKey(): string
    {
        return parent::getTableColumnsSessionKey().($this->isCryptoTab() ? '_crypto' : '');
    }

    /** @var array{json: string, templates: array<string,int>}|null */
    #[Locked]
    public ?array $walletPreview = null;

    #[Locked]
    public bool $walletPairingIssued = false;

    public function dehydrateWalletPreview(): void
    {
        if (($this->mountedActions[0]['name'] ?? null) !== 'importWallet') {
            $this->walletPreview = null;
        }
    }

    public function previewWalletPackage(#[SensitiveParameter] mixed $json, CryptoWalletImportService $service): ?string
    {
        abort_unless($this->getMountedAction()?->getName() === 'importWallet' && ImportWalletAction::allowed(), 403);
        $this->walletPreview = null;
        $index = array_key_last($this->mountedActions);
        $this->mountedActions[$index]['data']['selected'] = [];
        if (! is_string($json)) {
            return __('wallet_package.format');
        }

        try {
            $this->walletPreview = $service->preview(auth()->user(), $json);
        } catch (ValidationException $exception) {
            return $exception->errors()['package'][0] ?? __('wallet_package.format');
        }
        $this->mountedActions[$index]['data']['selected'] = array_keys($this->walletPreview['templates']);

        return null;
    }

    protected function headerFilterColumns(): array
    {
        return [
            'merchant.name' => 'merchant_id',
            'wallet_asset' => 'wallet_asset',
            'wallet_owner' => 'ownership',
            'wallet_assignment' => 'merchant_id',
            'wallet_checkout' => 'is_active',
            'is_active' => 'is_active',
            'ownership' => 'ownership',
            'site_products_exists' => 'product_sync',
        ];
    }

    #[Computed]
    public function financialMerchant(): ?Merchant
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return null;
        }

        $value = $actor->isPlatformStaff()
            ? ($this->getTableFilterState('merchant_id')['value'] ?? null)
            : $actor->merchant_id;

        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $merchantId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($merchantId === false) {
            return null;
        }

        $query = Merchant::query()->whereKey($merchantId)->where('status', true);
        $merchantIds = $actor->manageableMerchantIds();

        if ($merchantIds !== null) {
            $query->whereIn('id', $merchantIds);
        }

        return $query->first();
    }

    public function hasInvalidFinancialMerchantFilter(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->isPlatformStaff()
            && filled($this->getTableFilterState('merchant_id')['value'] ?? null)
            && $this->financialMerchant === null;
    }

    protected function handleTableFilterUpdates(): void
    {
        unset($this->financialMerchant);

        parent::handleTableFilterUpdates();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('walletTutorial')
                ->label(__('wallet_tutorial.title'))
                ->icon('heroicon-o-academic-cap')
                ->color('gray')
                ->visible(fn (): bool => WalletTutorial::canAccess())
                ->url(fn (): string => PaymentMethodResource::getUrl('wallet-tutorial')),
            WalletAccessAction::guide(),
            ImportWalletAction::make()->after(function (): void {
                if (! $this->isCryptoTab()) {
                    $this->activeTab = 'crypto';
                    $this->updatedActiveTab();
                }
            }),
            CreateAction::make()->url(fn (): string => PaymentMethodResource::getUrl('create', $this->isCryptoTab() ? ['type' => 'crypto'] : [])),
        ];
    }
}
