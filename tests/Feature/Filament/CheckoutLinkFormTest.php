<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CheckoutLinkResource\Pages\CreateCheckoutLink;
use App\Filament\Resources\CheckoutLinkResource\Pages\EditCheckoutLink;
use App\Models\CheckoutLink;
use App\Models\Merchant;
use App\Models\PaymentGroup;
use App\Models\User;
use App\Support\Countries;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

/**
 * 收款链接后台表单的金额一致性校验（需求 3）。
 *
 * 这是第一道闸门：配了商品/运费/税费就必须是固定金额，且各项加起来要和
 * 固定金额严格相等。放过去的话，客户在落地页下单时会被 OrderCreationService
 * 以 AMOUNT_MISMATCH / ITEMS_SUBTOTAL_MISMATCH 拒单——商户直到有客户来投诉
 * "付不了款"才会发现链接配错了，所以这一层必须在保存时就拦住。
 */
class CheckoutLinkFormTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    private PaymentGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMerchantAndApplication();

        $this->group = PaymentGroup::create([
            'merchant_id' => $this->merchant->id,
            'group_key' => 'group_default',
            'group_name' => 'Default Group',
            'is_active' => true,
        ]);

        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->merchantUser());
    }

    public function test_items_and_fees_determine_the_amount_without_a_manual_value(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'fixed_amount' => null,
                'shipping_fee' => '10.00',
                'tax' => '5.00',
                'discount' => '0.15',
                'items' => [
                    ['product_name' => 'TV Box', 'unit_price' => '50.00', 'quantity' => 2],
                    ['product_name' => 'Cable', 'unit_price' => '0.10', 'quantity' => 3],
                ],
            ]))
            ->assertFormFieldReadOnly('fixed_amount')
            ->call('create')
            ->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();

        $this->assertSame('115.15', $link->fixed_amount);
        $this->assertCount(2, $link->items);
        // slug 是保存时生成的，必须足够长才猜不出来（落地页没有其他鉴权）。
        $this->assertSame(24, strlen($link->slug));
    }

    public function test_link_can_be_created_disabled_and_enabled_when_editing(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->assertFormSet(['is_active' => true])
            ->fillForm($this->formData(['is_active' => false]))
            ->call('create')
            ->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();
        $this->assertFalse($link->is_active);

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormSet(['is_active' => false])
            ->fillForm(['is_active' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($link->fresh()->is_active);
    }

    public function test_auto_redirect_is_enabled_by_default_and_can_be_disabled(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->assertFormSet(['auto_redirect' => true])
            ->fillForm($this->formData(['auto_redirect' => false]))
            ->call('create')->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();
        $this->assertFalse($link->auto_redirect);
        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormSet(['auto_redirect' => false])
            ->fillForm(['auto_redirect' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($link->fresh()->auto_redirect);
    }

    public function test_merchant_can_save_own_google_maps_key(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['google_maps_browser_key' => 'merchant-test-key']))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('merchant-test-key', CheckoutLink::withoutGlobalScopes()->firstOrFail()->google_maps_browser_key);
    }

    public function test_country_picker_shows_every_country_once_in_seven_continents(): void
    {
        app()->setLocale('zh_CN');

        Livewire::test(CreateCheckoutLink::class)
            ->assertSee('全选')
            ->assertSee('取消全选')
            ->assertSee('展开')
            ->assertFormFieldExists('supported_countries', function (Select $field): bool {
                $groups = $field->getOptions();
                $codes = array_merge(...array_map('array_keys', array_values($groups)));

                $this->assertCount(7, $groups);
                $this->assertCount(249, $codes);
                $this->assertEqualsCanonicalizing(array_keys(Countries::all()), $codes);
                $this->assertSame('filament.resources.checkout-link-resource.country-picker', $field->getView());
                $this->assertStringContainsString('日本 · Japan (JP)', $groups['亚洲']['JP']);
                $this->assertArrayHasKey('GB', $groups['欧洲']);
                $this->assertArrayHasKey('MX', $groups['北美洲']);
                $this->assertArrayHasKey('BR', $groups['南美洲']);
                $this->assertArrayHasKey('PN', $groups['大洋洲']);
                $this->assertArrayHasKey('ZW', $groups['非洲']);
                $this->assertArrayHasKey('AQ', $groups['南极洲']);

                return true;
            });
    }

    public function test_merchant_can_save_a_continent_then_exclude_individual_countries(): void
    {
        $europe = array_keys(Countries::byContinent()['europe']);
        $selection = ['JP', ...$europe];

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['supported_countries' => $selection]))
            ->call('create')->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();
        $withoutTwo = array_values(array_diff($selection, ['DE', 'FR']));

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormSet(['supported_countries' => $selection])
            ->fillForm(['supported_countries' => $withoutTwo])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame($withoutTwo, $link->fresh()->supported_countries);
        $this->assertEqualsCanonicalizing($withoutTwo, array_keys($link->fresh()->availableCountries()));
    }

    public function test_merchant_can_limit_supported_countries(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['supported_countries' => ['DE', 'FR']]))
            ->call('create')
            ->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(['DE', 'FR'], $link->supported_countries);

        app()->setLocale('en');
        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertSee('Select all')
            ->assertSee('Collapse')
            ->assertFormFieldExists('supported_countries', fn (Select $field): bool => $field->getOptions()['Europe']['DE'] === 'Germany (DE)')
            ->assertFormSet(['supported_countries' => ['DE', 'FR']])
            ->fillForm(['supported_countries' => ['JP', 'ZW', 'AQ', 'PN']])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['JP', 'ZW', 'AQ', 'PN'], $link->fresh()->supported_countries);

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormSet(['supported_countries' => ['JP', 'ZW', 'AQ', 'PN']])
            ->fillForm(['supported_countries' => []])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(Countries::all(), $link->fresh()->availableCountries());
    }

    public function test_country_picker_rejects_unknown_country_codes(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['supported_countries' => ['DE', 'ZZ']]))
            ->call('create')
            ->assertHasFormErrors(['supported_countries.1']);

        $this->assertDatabaseCount('checkout_links', 0);
    }

    public function test_merchant_can_add_a_customer_notice(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['customer_notice' => "Please check your address.\nWe ship on weekdays."]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(
            "Please check your address.\nWe ship on weekdays.",
            CheckoutLink::withoutGlobalScopes()->firstOrFail()->customer_notice
        );
    }

    /**
     * 内部名称（link_name）是必填（需求 F2.2）。
     *
     * 它和 title 各管一头：title 是给客户看的标题，link_name 是后台认链接用的内部标识。
     * 两个都必填，缺了哪个都不行——这也是本次改动最容易踩的回归点，
     * 所以单独钉一个用例，避免以后有人把 required 去掉。
     */
    public function test_link_name_is_required(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['link_name' => null]))
            ->call('create')
            ->assertHasFormErrors(['link_name' => 'required']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    /**
     * USD 必须可选（基准币种）。
     *
     * 回归背景：`exchange.supported_currencies` 的默认值一度只有 EUR/JPY/GBP，
     * 一旦有人重跑 SystemConfigSeeder（它用 updateOrInsert），这项配置就会被
     * 覆盖回不含 USD 的默认值，收款链接与手工建单的币种下拉里美元就凭空消失了。
     * 这里从表单兜底值这一侧钉住，配合 seeder 与 CheckoutLinkResource 的默认值。
     */
    public function test_usd_is_available_as_a_currency(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['currency' => 'USD']))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('USD', CheckoutLink::withoutGlobalScopes()->firstOrFail()->currency);
    }

    public function test_submitted_fixed_amount_is_replaced_by_the_item_total(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'fixed_amount' => '999.00',
                'shipping_fee' => '10.00',
                'items' => [
                    ['product_name' => 'TV Box', 'unit_price' => '50.00', 'quantity' => 2],
                ],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('110.00', CheckoutLink::withoutGlobalScopes()->firstOrFail()->fixed_amount);
    }

    public function test_editing_items_recalculates_the_amount_and_rejects_nonpositive_totals(): void
    {
        $link = $this->createLink();
        $item = $link->items()->create(['product_name' => 'TV Box', 'unit_price' => '100.00', 'quantity' => 1]);
        $path = 'data.items.record-'.$item->id;

        $form = Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormFieldReadOnly('fixed_amount')
            ->set($path.'.unit_price', '3.33')
            ->set($path.'.quantity', 3)
            ->set('data.shipping_fee', '1.00')
            ->set('data.tax', '0.01')
            ->set('data.discount', '11.00')
            ->call('save')
            ->assertHasFormErrors(['fixed_amount' => 'min']);

        $this->assertSame('100.00', $link->fresh()->fixed_amount);
        $this->assertSame(1, $item->fresh()->quantity);

        $form->set('data.discount', '0.50')
            ->set('data.fixed_amount', '999.00')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('10.50', $link->fresh()->fixed_amount);
        $this->assertSame('9.99', $link->fresh()->itemsSubtotal());
    }

    public function test_invalid_amounts_and_fractional_quantities_are_not_silently_rounded(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'shipping_fee' => '1e2',
                'tax' => '0.009',
                'items' => [
                    ['product_name' => 'Cable', 'unit_price' => '0.999', 'quantity' => '2.5'],
                    ['product_name' => 'Box', 'unit_price' => '0.01', 'quantity' => '2147483648'],
                ],
            ]))
            ->call('create')
            ->assertHasFormErrors([
                'shipping_fee' => 'decimal',
                'tax' => 'decimal',
                'items.0.unit_price' => 'decimal',
                'items.0.quantity' => 'integer',
                'items.1.quantity' => 'max',
            ]);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_an_oversized_subtotal_is_rejected_even_when_the_discount_reduces_the_total(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'discount' => '1.00',
                'items' => [['product_name' => 'Cable', 'unit_price' => '5000000000000.00', 'quantity' => 2]],
            ]))
            ->call('create')
            ->assertHasFormErrors(['fixed_amount']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_customer_amount_hides_items_and_fees_and_adding_an_item_locks_fixed_mode(): void
    {
        $rangeLabel = __('admin.checkout_link.amount_modes.range_short');
        $addLabel = __('admin.checkout_link.actions.add_item');

        Livewire::test(CreateCheckoutLink::class)
            ->assertSeeText($rangeLabel)
            ->set('data.amount_mode', CheckoutLink::MODE_RANGE)
            ->assertFormFieldVisible('min_amount')
            ->assertFormFieldVisible('max_amount')
            ->assertFormFieldHidden('fixed_amount')
            ->assertFormFieldHidden('items')
            ->assertDontSeeText($addLabel)
            ->assertFormFieldHidden('shipping_fee')
            ->assertFormFieldHidden('tax')
            ->assertFormFieldHidden('discount')
            ->set('data.amount_mode', CheckoutLink::MODE_FIXED)
            ->assertFormFieldVisible('items')
            ->assertSeeText($addLabel)
            ->callAction(TestAction::make('add')->schemaComponent('items'))
            ->assertDontSeeText($rangeLabel)
            ->assertFormSet(['amount_mode' => CheckoutLink::MODE_FIXED])
            ->assertFormFieldVisible('fixed_amount')
            ->assertFormFieldHidden('min_amount')
            ->assertFormFieldHidden('max_amount');
    }

    public function test_removing_the_last_item_and_zeroing_fees_allows_switching_to_a_range_in_one_save(): void
    {
        $link = $this->createLink(['shipping_fee' => '10.00']);
        $item = $link->items()->create(['product_name' => 'TV Box', 'unit_price' => '90.00', 'quantity' => 1]);
        $rangeLabel = __('admin.checkout_link.amount_modes.range_short');

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertDontSeeText($rangeLabel)
            ->callAction(TestAction::make('delete')->schemaComponent('items')->arguments(['item' => 'record-'.$item->id]))
            ->assertDontSeeText($rangeLabel)
            ->set('data.shipping_fee', '0.00')
            ->assertSeeText($rangeLabel)
            ->set('data.amount_mode', CheckoutLink::MODE_RANGE)
            ->fillForm(['min_amount' => '2.50', 'max_amount' => '50.00'])
            ->call('save')
            ->assertHasNoFormErrors();

        $link->refresh();
        $this->assertSame(CheckoutLink::MODE_RANGE, $link->amount_mode);
        $this->assertSame('0.00', $link->shipping_fee);
        $this->assertCount(0, $link->items);

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormFieldHidden('items')
            ->assertFormSet(['min_amount' => '2.50', 'max_amount' => '50.00']);
    }

    public function test_range_maximum_cannot_be_less_than_the_minimum(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'amount_mode' => CheckoutLink::MODE_RANGE,
                'min_amount' => '50.00',
                'max_amount' => '10.00',
            ]))
            ->call('create')
            ->assertHasFormErrors(['max_amount' => 'gte']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_range_mode_is_rejected_once_items_exist(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'amount_mode' => CheckoutLink::MODE_RANGE,
                'fixed_amount' => null,
                'min_amount' => '10.00',
                'max_amount' => '500.00',
                'items' => [
                    ['product_name' => 'TV Box', 'unit_price' => '50.00', 'quantity' => 2],
                ],
            ]))
            // 断言字段级校验全过——否则"没建出来"可能只是某个字段填错了，
            // 而不是金额一致性规则真的生效了（这个假阳性实际发生过）。
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_range_mode_without_items_or_fees_is_allowed(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'amount_mode' => CheckoutLink::MODE_RANGE,
                'fixed_amount' => null,
                'min_amount' => '10.00',
                'max_amount' => '500.00',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();

        $this->assertSame(CheckoutLink::MODE_RANGE, $link->amount_mode);
    }

    /**
     * 只配了运费、没配商品，同样触发"必须固定金额"的约束——
     * 运费本身就是一笔要加进总额的钱，客户自己输金额就无从核对。
     */
    public function test_shipping_fee_alone_forces_fixed_amount(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'amount_mode' => CheckoutLink::MODE_RANGE,
                'fixed_amount' => null,
                'min_amount' => '10.00',
                'max_amount' => '500.00',
                'shipping_fee' => '10.00',
            ]))
            // 断言字段级校验全过——否则"没建出来"可能只是某个字段填错了，
            // 而不是金额一致性规则真的生效了（这个假阳性实际发生过）。
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_one_selected_group_is_stored_as_the_default_without_customer_choices(): void
    {
        Livewire::test(CreateCheckoutLink::class)
            ->assertSee(__('admin.checkout_link.group_panel.title'))
            ->fillForm($this->formData())
            ->call('create')
            ->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();

        $this->assertSame($this->group->id, $link->payment_group_id);
        $this->assertNull($link->payment_group_ids);
    }

    public function test_extra_groups_are_stored_apart_from_the_default(): void
    {
        $second = $this->makeGroup('group_card', 'Card Group');

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'paymentGroups' => [
                    ['id' => $this->group->id, 'is_default' => false],
                    ['id' => $second->id, 'is_default' => true],
                ],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $link = CheckoutLink::withoutGlobalScopes()->firstOrFail();

        $this->assertSame($second->id, $link->payment_group_id);
        $this->assertSame([$this->group->id], $link->payment_group_ids);
    }

    public function test_edit_form_keeps_the_saved_default_group(): void
    {
        $second = $this->makeGroup('group_card', 'Card Group');
        $link = $this->createLink([
            'payment_group_id' => $second->id,
            'payment_group_ids' => [$this->group->id],
        ]);

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertFormSet([
                'paymentGroups' => [
                    ['id' => $second->id, 'is_default' => true],
                    ['id' => $this->group->id, 'is_default' => false],
                ],
            ])
            ->assertSee(__('admin.checkout_link.help.merchant_immutable'))
            ->fillForm([
                'paymentGroups' => [
                    ['id' => $this->group->id, 'is_default' => true],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $link->refresh();

        $this->assertSame($this->group->id, $link->payment_group_id);
        $this->assertNull($link->payment_group_ids);
    }

    public function test_saving_requires_exactly_one_default_group(): void
    {
        $second = $this->makeGroup('group_card', 'Card Group');

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['paymentGroups' => []]))
            ->call('create')
            ->assertHasFormErrors(['paymentGroups']);

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'paymentGroups' => [
                    ['id' => $this->group->id, 'is_default' => true],
                    ['id' => $second->id, 'is_default' => true],
                ],
            ]))
            ->call('create')
            ->assertHasFormErrors(['paymentGroups']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_an_inactive_group_cannot_be_the_default(): void
    {
        $this->group->update(['is_active' => false]);

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData())
            ->call('create')
            ->assertHasFormErrors(['paymentGroups']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_another_merchants_payment_group_is_rejected(): void
    {
        $other = $this->makeMerchant('Other Merchant');
        $foreign = PaymentGroup::create([
            'merchant_id' => $other->id,
            'group_key' => 'foreign_group',
            'group_name' => 'Foreign Group',
            'is_active' => true,
        ]);

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData([
                'paymentGroups' => [
                    ['id' => $foreign->id, 'is_default' => true],
                ],
            ]))
            ->call('create')
            ->assertHasFormErrors(['paymentGroups']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_a_merchant_user_cannot_create_a_link_for_another_merchant(): void
    {
        $other = $this->makeMerchant('Other Merchant');

        Livewire::test(CreateCheckoutLink::class)
            ->fillForm($this->formData(['merchant_id' => $other->id]))
            ->call('create')
            ->assertHasFormErrors(['merchant_id']);

        $this->assertSame(0, CheckoutLink::withoutGlobalScopes()->count());
    }

    public function test_editing_cannot_move_the_link_to_another_merchant(): void
    {
        $link = $this->createLink();
        $other = $this->makeMerchant('Other Merchant');
        $this->actingAs(User::factory()->create([
            'is_super_admin' => true,
            'merchant_id' => null,
            'status' => true,
        ]));

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->fillForm([
                'merchant_id' => $other->id,
                'title' => 'Renamed checkout',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $link->refresh();

        $this->assertSame($this->merchant->id, $link->merchant_id);
        $this->assertSame('Renamed checkout', $link->title);
    }

    public function test_a_deleted_group_remains_selected_until_it_is_removed(): void
    {
        $deleted = $this->makeGroup('group_old', 'Old Group');
        $deleted->delete();
        $link = $this->createLink([
            'payment_group_ids' => [$deleted->id],
        ]);

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->assertSee('Old Group')
            ->assertSee(__('admin.checkout_link.group_panel.deleted'))
            ->fillForm([
                'paymentGroups' => [
                    ['id' => $this->group->id, 'is_default' => true],
                    ['id' => $deleted->id, 'is_default' => false],
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['paymentGroups']);

        $this->assertSame([$deleted->id], $link->fresh()->payment_group_ids);

        Livewire::test(EditCheckoutLink::class, ['record' => $link->id])
            ->fillForm([
                'paymentGroups' => [
                    ['id' => $this->group->id, 'is_default' => true],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($link->fresh()->payment_group_ids);
    }

    public function test_the_model_rejects_moving_a_checkout_link_to_another_merchant(): void
    {
        $link = $this->createLink();
        $other = $this->makeMerchant('Other Merchant');

        try {
            $link->update(['merchant_id' => $other->id]);
            $this->fail('Moving a checkout link to another merchant was accepted.');
        } catch (ValidationException) {
            $this->assertSame($this->merchant->id, $link->fresh()->merchant_id);
        }
    }

    private function formData(array $overrides = []): array
    {
        return array_merge([
            'merchant_id' => $this->merchant->id,
            'application_id' => $this->application->id,
            'paymentGroups' => [
                ['id' => $this->group->id, 'is_default' => true],
            ],
            'link_name' => 'TV Box Link',
            'title' => 'TV box - model 209343 checkout',
            'currency' => 'EUR',
            'amount_mode' => CheckoutLink::MODE_FIXED,
            'fixed_amount' => '100.00',
            'shipping_fee' => '0.00',
            'tax' => '0.00',
            'discount' => '0.00',
            'is_active' => true,
            'items' => [],
        ], $overrides);
    }

    private function merchantUser(): User
    {
        $user = User::create([
            'name' => 'Merchant User',
            'email' => 'merchant-user@example.com',
            'password' => bcrypt('secret'),
            'merchant_id' => $this->merchant->id,
        ]);

        $user->assignRole(Role::where('merchant_id', $this->merchant->id)->where('name', '订单管理员')->firstOrFail());

        return $user->fresh();
    }

    private function makeMerchant(string $name): Merchant
    {
        return Merchant::create([
            'name' => $name,
            'contact_person' => 'Owner',
            'contact_phone' => '123456',
            'contact_email' => strtolower(str_replace(' ', '-', $name)).'@example.com',
        ]);
    }

    private function makeGroup(string $key, string $name): PaymentGroup
    {
        return PaymentGroup::create([
            'merchant_id' => $this->merchant->id,
            'group_key' => $key,
            'group_name' => $name,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createLink(array $overrides = []): CheckoutLink
    {
        return CheckoutLink::create(array_merge([
            'merchant_id' => $this->merchant->id,
            'application_id' => $this->application->id,
            'payment_group_id' => $this->group->id,
            'link_name' => 'TV Box Link',
            'title' => 'TV box - model 209343 checkout',
            'currency' => 'EUR',
            'amount_mode' => CheckoutLink::MODE_FIXED,
            'fixed_amount' => '100.00',
            'shipping_fee' => '0.00',
            'tax' => '0.00',
            'discount' => '0.00',
            'is_active' => true,
        ], $overrides));
    }
}
