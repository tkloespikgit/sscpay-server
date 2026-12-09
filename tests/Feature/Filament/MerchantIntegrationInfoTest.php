<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\MerchantResource\Pages\ListMerchants;
use App\Models\Application;
use App\Models\Merchant;
use App\Models\User;
use App\Support\Permissions;
use DOMDocument;
use DOMXPath;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class MerchantIntegrationInfoTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    #[TestWith([true, 'api.example.test', 'https://api.example.test'])]
    #[TestWith([false, null, 'https://site.example.test:8443'])]
    public function test_modal_shows_only_the_selected_merchants_current_applications_and_payment_groups(
        bool $superAdmin,
        ?string $apiDomain,
        string $expectedRoot,
    ): void {
        $this->app->setLocale('zh_CN');
        config(['app.url' => 'https://site.example.test:8443/', 'app.api_domain' => $apiDomain]);
        $this->createMerchantAndApplication();
        $user = User::factory()->create(['is_super_admin' => $superAdmin, 'status' => true]);
        if (! $superAdmin) {
            $user->givePermissionTo([Permissions::MERCHANTS_MANAGE, Permissions::APPLICATIONS_MANAGE, Permissions::PAYMENT_GROUPS_MANAGE]);
            $this->merchant->update(['owner_id' => $user->id]);
        }
        $inactiveApp = Application::createWithCredentials([
            'merchant_id' => $this->merchant->id, 'name' => 'Inactive "A&B" <Store>', 'status' => false,
        ]);
        $this->merchant->paymentGroups()->create(['group_name' => 'Cards', 'group_key' => 'group_cards']);
        $this->merchant->paymentGroups()->create(['group_name' => 'Inactive Group', 'group_key' => 'group_inactive', 'is_active' => false]);
        $deletedApp = Application::createWithCredentials(['merchant_id' => $this->merchant->id, 'name' => 'Deleted App']);
        $deletedApp->delete();
        $this->merchant->paymentGroups()->create(['group_name' => 'Deleted Group', 'group_key' => 'group_deleted'])->delete();
        $otherMerchant = Merchant::create(['name' => 'Second Merchant', 'owner_id' => $user->id]);
        $otherApp = Application::createWithCredentials(['merchant_id' => $otherMerchant->id, 'name' => 'Second Store']);
        $otherMerchant->paymentGroups()->create(['group_name' => 'Second Group', 'group_key' => 'group_second']);
        $action = TestAction::make('merchantIntegrationInfo')->table($this->merchant);
        $inactiveSuffix = __('admin.merchant.integration.inactive_suffix');

        $page = Livewire::actingAs($user)->test(ListMerchants::class)
            ->assertCanSeeTableRecords([$this->merchant, $otherMerchant])
            ->assertDontSee([$this->application->api_key, $otherApp->api_key], stripInitialData: false)
            ->assertActionVisible($action)
            ->mountAction($action)
            ->assertOk()
            ->assertActionMounted($action)
            ->assertMountedActionModalSee([
                $expectedRoot, $this->application->name, $this->application->app_id, $this->application->api_key,
                $inactiveApp->name.$inactiveSuffix, $inactiveApp->app_id, $inactiveApp->api_key,
                'Cards', 'group_cards', 'Inactive Group'.$inactiveSuffix, 'group_inactive',
            ])
            ->assertMountedActionModalDontSee([
                $this->application->name.$inactiveSuffix, 'Cards'.$inactiveSuffix,
                $expectedRoot.'/api', $otherApp->name, $otherApp->app_id, $otherApp->api_key, 'Second Group', 'group_second',
                $deletedApp->name, $deletedApp->app_id, $deletedApp->api_key, 'Deleted Group', 'group_deleted',
            ]);

        $this->assertCopyButtonText($page->getMountedActionModalHtml(), <<<TEXT
            Test Merchant 的对接信息
            商户 API 根地址：{$expectedRoot}

            应用
            应用名称：Test App
            App ID：{$this->application->app_id}
            API Key：{$this->application->api_key}

            应用名称：Inactive "A&B" <Store>（已停用）
            App ID：{$inactiveApp->app_id}
            API Key：{$inactiveApp->api_key}

            支付组
            组名：Cards
            组标识（group_key）：group_cards

            组名：Inactive Group（已停用）
            组标识（group_key）：group_inactive
            TEXT);
    }

    public function test_closing_the_modal_clears_credentials_and_an_empty_merchant_shows_both_placeholders(): void
    {
        $this->app->setLocale('en');
        config(['app.url' => 'https://site.example.test', 'app.api_domain' => null]);
        $this->createMerchantAndApplication();
        $emptyMerchant = Merchant::create(['name' => 'Empty Merchant']);
        $user = User::factory()->create(['is_super_admin' => true, 'status' => true]);

        $page = Livewire::actingAs($user)->test(ListMerchants::class)
            ->mountAction(TestAction::make('merchantIntegrationInfo')->table($this->merchant))
            ->assertMountedActionModalSee($this->application->api_key)
            ->unmountAction()
            ->assertActionNotMounted();

        $this->assertStringNotContainsString($this->application->api_key, json_encode([$page->snapshot, $page->effects], JSON_THROW_ON_ERROR));
        $page->mountAction(TestAction::make('merchantIntegrationInfo')->table($emptyMerchant))
            ->assertMountedActionModalSee([
                __('admin.merchant.integration.no_applications'),
                __('admin.merchant.integration.no_payment_groups'),
            ])
            ->assertMountedActionModalDontSee($this->application->api_key);

        $this->assertCopyButtonText($page->getMountedActionModalHtml(), <<<'TEXT'
            Integration details for Empty Merchant
            Merchant API base URL: https://site.example.test

            Applications
            This merchant has no applications.

            Payment Groups
            This merchant has no payment groups.
            TEXT);
    }

    #[TestWith([Permissions::APPLICATIONS_MANAGE])]
    #[TestWith([Permissions::PAYMENT_GROUPS_MANAGE])]
    public function test_a_manager_with_only_one_integration_permission_cannot_open_the_modal(string $permission): void
    {
        $this->createMerchantAndApplication();
        $manager = User::factory()->create(['status' => true]);
        $manager->givePermissionTo([Permissions::MERCHANTS_MANAGE, $permission]);
        $this->merchant->update(['owner_id' => $manager->id]);
        $action = TestAction::make('merchantIntegrationInfo')->table($this->merchant);

        Livewire::actingAs($manager)->test(ListMerchants::class)
            ->assertActionHidden($action)
            ->mountAction($action)
            ->assertActionNotMounted()
            ->assertDontSee($this->application->api_key);
    }

    public function test_a_manager_cannot_open_the_modal_for_an_unassigned_merchant(): void
    {
        $this->createMerchantAndApplication();
        $manager = User::factory()->create(['status' => true]);
        $manager->givePermissionTo([Permissions::MERCHANTS_MANAGE, Permissions::APPLICATIONS_MANAGE, Permissions::PAYMENT_GROUPS_MANAGE]);

        Livewire::actingAs($manager)->test(ListMerchants::class)
            ->assertCanNotSeeTableRecords([$this->merchant])
            ->mountAction(TestAction::make('merchantIntegrationInfo')->table($this->merchant))
            ->assertActionNotMounted()
            ->assertDontSee($this->application->api_key);
    }

    private function assertCopyButtonText(string $html, string $expected): void
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $buttons = (new DOMXPath($document))->query('//button[@data-integration-text]');

        $this->assertCount(1, $buttons);
        $this->assertSame($expected, $buttons->item(0)->getAttribute('data-integration-text'));
    }
}
