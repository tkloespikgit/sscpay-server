<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CombinedOrders\Pages\ManageCombinedOrders;
use App\Filament\Resources\CombinedOrders\Pages\ViewCombinedOrder;
use App\Models\CombinedOrder;
use App\Models\Merchant;
use App\Models\User;
use App\Services\MerchantRoleProvisioningService;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class CombinedReceiptAdminTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupCombinedPayments();
        Filament::setCurrentPanel('merchant');
    }

    public function test_finance_operator_confirms_the_remaining_amount_and_only_authorized_users_can_access_proof(): void
    {
        Storage::fake('local');
        $parent = $this->partialOrder();
        $user = $this->financeOperator();
        $content = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        $proof = UploadedFile::fake()->createWithContent('bank.pdf', $content);

        $page = Livewire::actingAs($user)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->assertActionVisible('confirmReceipt')
            ->mountAction('confirmReceipt')
            ->assertSee('40.00 USD')
            ->assertFormFieldExists('source', fn (Radio $field): bool => array_keys($field->getOptions()) === ['order', 'platform', 'merchant'])
            ->fillForm([
                'source' => 'merchant', 'reference' => 'WIRE-A123',
                'reason' => 'Confirmed <script>alert(9)</script>', 'proof' => $proof,
                'mfa_code' => $this->code($user),
            ])->callMountedAction()
            ->assertHasNoActionErrors()->assertNotified(__('combined.receipt.confirmed'))
            ->assertDispatched('refresh-sidebar')
            ->assertActionHidden('confirmReceipt')->assertActionVisible('downloadReceiptProof')
            ->assertSee('WIRE-A123')->assertDontSeeHtml('<script>alert(9)</script>');

        $this->assertSame('paid', $parent->refresh()->status);
        $receipt = $parent->receipt()->sole();
        $this->assertSame('40.00', $receipt->amount);
        Storage::disk('local')->assertExists($receipt->proof_path);
        $page->assertDontSee($receipt->proof_path)
            ->callAction('downloadReceiptProof')->assertFileDownloaded('receipt-'.$parent->id.'.pdf', $content);

        $viewer = User::factory()->create(['merchant_id' => $parent->merchant_id, 'status' => true]);
        $viewer->givePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        Livewire::actingAs($viewer)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->assertOk()->assertActionHidden('downloadReceiptProof')
            ->assertDontSee('WIRE-A123')->assertDontSee($receipt->proof_path)
            ->call('mountAction', 'downloadReceiptProof')->assertNoFileDownloaded();

        $other = $this->combinedParent(['merchant_id' => Merchant::create(['name' => 'Other'])->id]);
        Livewire::actingAs($user)->test(ViewCombinedOrder::class, ['record' => $other->id])->assertNotFound();
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]);
        Livewire::actingAs($admin)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->callAction('downloadReceiptProof')->assertFileDownloaded('receipt-'.$parent->id.'.pdf', $content);
    }

    public function test_receipt_action_requires_a_grant_and_rejects_invalid_or_stale_data(): void
    {
        $parent = $this->partialOrder();
        $viewer = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $viewer->givePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        Livewire::actingAs($viewer)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->assertActionHidden('confirmReceipt');

        $operator = $this->financeOperator();
        $page = Livewire::actingAs($operator)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->callAction('confirmReceipt', data: [])
            ->assertHasActionErrors(['source' => 'required', 'reference' => 'required', 'reason' => 'required', 'mfa_code' => 'required']);

        $parent->increment('version');
        $page->fillForm(['source' => 'merchant', 'reason' => 'Cash payment', 'reference' => 'TX-21', 'mfa_code' => $this->code($operator)])
            ->callMountedAction()->assertNotified(__('combined_receipt.changed'));
        $this->assertFalse($parent->receipt()->exists());
        $this->assertSame('partially_paid', $parent->refresh()->status);
    }

    public function test_platform_receipts_and_possible_duplicate_payments_can_be_filtered_separately(): void
    {
        $parent = $this->partialOrder();
        $other = $this->combinedParent();
        $user = $this->financeOperator();

        Livewire::actingAs($user)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->callAction('confirmReceipt', data: [
                'source' => 'platform', 'reference' => 'BANK-449', 'reason' => 'Transfer to platform', 'mfa_code' => $this->code($user),
            ])->assertHasNoActionErrors()->assertNotified(__('combined.receipt.confirmed'))
            ->assertSee(__('combined.receipt.awaiting'))->assertActionHidden('downloadReceiptProof');

        Filament::bootCurrentPanel();
        Livewire::test(ManageCombinedOrders::class)
            ->assertSeeHtml('data-order-header-filter="receipt_state"')
            ->call('applyOrderHeaderFilter', 'receipt_state', 'awaiting')
            ->assertCanSeeTableRecords([$parent])->assertCanNotSeeTableRecords([$other])
            ->filterTable('receipt_state', 'duplicate')->assertCanNotSeeTableRecords([$parent]);

        $parent->receipt()->update(['duplicate_paid_at' => now()]);
        Livewire::test(ManageCombinedOrders::class)->filterTable('receipt_state', 'duplicate')
            ->assertCanSeeTableRecords([$parent])->assertCanNotSeeTableRecords([$other]);
        Livewire::test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->assertSee(__('combined.receipt.duplicate_help'));
    }

    public function test_an_old_dialog_cannot_close_a_new_attempt_and_a_fresh_one_warns_about_external_links(): void
    {
        $parent = $this->partialOrder();
        $finance = $this->financeOperator();
        $page = Livewire::actingAs($finance)->test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->assertActionExists('confirmReceipt', fn (Action $action): bool => ! str_contains($action->getModalDescription(), __('combined.receipt.local_close')))
            ->mountAction('confirmReceipt')->assertActionMounted('confirmReceipt');
        $pending = $this->makeOrder('CURRENT', $parent->merchant_order_no.'-S002', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 2, 'status' => 'pending',
            'payment_method_id' => $parent->children()->sole()->payment_method_id, 'amount' => '40.00',
            'converted_amount' => '40.00', 'pay_url' => 'https://pay.example.com/old',
        ]);
        $parent->update(['current_order_id' => $pending->id, 'next_sequence' => 3]);
        $data = [
            'source' => 'merchant', 'reason' => 'Cash payment', 'reference' => 'TX-21', 'mfa_code' => $this->code($finance),
        ];

        $page->fillForm($data)->callMountedAction()->assertNotified(__('combined_receipt.changed'));
        Http::assertNothingSent();
        $this->assertSame('pending', $pending->refresh()->status);

        Http::fake(['*/order-query*' => Http::response(['code' => 0, 'data' => [
            's_order_id' => 'CURRENT', 'status' => 'pending', 'amount' => '40.00', 'currency' => 'USD',
        ]])]);
        Livewire::test(ViewCombinedOrder::class, ['record' => $parent->id])
            ->assertActionExists('confirmReceipt', fn (Action $action): bool => str_contains($action->getModalDescription(), __('combined.receipt.local_close')))
            ->mountAction('confirmReceipt')->assertActionMounted('confirmReceipt')
            ->fillForm($data)->callMountedAction()->assertHasNoActionErrors()
            ->assertNotified(__('combined.receipt.confirmed'))->assertActionHidden('confirmReceipt')
            ->assertSee(__('admin.order.statuses.cancelled'));
        Http::assertSentCount(1);
        $this->assertSame('cancelled', $pending->refresh()->status);
        $this->assertNull($pending->pay_url);
        $this->assertSame('paid', $parent->refresh()->status);
    }

    private function partialOrder(): CombinedOrder
    {
        $parent = $this->combinedParent([
            'original_amount' => '140.00', 'amount' => '140.00', 'converted_amount' => '140.00',
            'paid_amount' => '100.00', 'paid_converted_amount' => '100.00',
            'remaining_amount' => '40.00', 'remaining_converted_amount' => '40.00',
            'status' => 'partially_paid', 'version' => 1, 'next_sequence' => 2, 'first_paid_at' => now(),
        ]);
        $method = $this->combinedMethod();
        $this->makeOrder('PAID-CHILD', $parent->merchant_order_no.'-S001', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 1, 'payment_group_id' => $this->group->id,
            'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'status' => 'paid', 'paid_at' => now(),
        ]);

        return $parent;
    }

    private function financeOperator(): User
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->assignRole(Role::query()->where('merchant_id', $user->merchant_id)
            ->where('name', MerchantRoleProvisioningService::FINANCE_ADMIN_LABEL)->sole());
        $user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        return $user;
    }

    private function code(User $user): string
    {
        return app(AppAuthentication::class)->getCurrentCode($user, $user->getAppAuthenticationSecret());
    }
}
