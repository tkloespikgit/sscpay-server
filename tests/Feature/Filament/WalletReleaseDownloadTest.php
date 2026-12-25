<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Filament\Resources\PaymentMethodResource\Pages\WalletTutorial;
use App\Models\Observer;
use App\Models\User;
use App\Services\WalletReleaseService;
use App\Support\Permissions;
use App\Support\WalletReleaseManifest;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestView;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class WalletReleaseDownloadTest extends TestCase
{
    use CreatesTestOrders;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->createMerchantAndApplication();
    }

    #[TestWith(['super', 'zh_CN', '钱包图文教程'])]
    #[TestWith(['agent', 'zh_CN', '钱包图文教程'])]
    #[TestWith(['merchant', 'en', 'Wallet walkthrough'])]
    public function test_payment_methods_link_to_the_localized_wallet_tutorial_for_the_viewers_role(
        string $role, string $locale, string $title,
    ): void {
        $this->signInForWalletGuide($role, $locale);
        $index = PaymentMethodResource::getUrl('index');
        $cryptoIndex = PaymentMethodResource::getUrl('index', ['tab' => 'crypto']);
        $tutorial = PaymentMethodResource::getUrl('wallet-tutorial');

        $this->get($index)->assertOk()->assertSeeText($title)->assertSeeHtml('href="'.$tutorial.'"');
        $this->get($tutorial)->assertOk()->assertSeeText($title)
            ->assertSeeText(__('wallet_access_ui.guide.custody.'.$role))
            ->assertSeeText(__('wallet_tutorial.download'))->assertSeeHtml('href="'.$cryptoIndex.'"')
            ->assertDontSee('wallet_tutorial.');
    }

    #[TestWith(['zh_CN'])]
    #[TestWith(['en'])]
    public function test_each_wallet_tutorial_step_pairs_its_screenshot_with_localized_numbered_instructions(string $locale): void
    {
        $this->signInForWalletGuide('merchant', $locale);
        $steps = __('wallet_tutorial.steps');

        $response = $this->get(PaymentMethodResource::getUrl('wallet-tutorial'))->assertOk();

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8" ?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        foreach (['trc20' => 'TRX', 'erc20' => 'ETH', 'eth' => 'ETH', 'btc' => 'sat/vB', 'ltc' => 'litoshi/vB'] as $asset => $unit) {
            $this->assertCount(1, $xpath->query("//button[@data-asset='{$asset}']"));
            $cost = __('wallet_tutorial.fees.'.$asset.'.cost');
            $this->assertStringContainsString($unit, $cost);
            if ($asset === 'eth' || $asset === 'erc20') {
                $this->assertStringContainsString('gas', strtolower($cost));
            }
            $response->assertSeeText($cost)->assertSeeText(__('wallet_tutorial.fees.'.$asset.'.method'));
        }
        $screens = $xpath->query('//article[@data-screen]');
        $this->assertCount(count($steps), $screens);
        foreach (array_keys($steps) as $index => $key) {
            $screen = $screens->item($index);
            $path = 'images/wallet-tutorial/'.$key.'.png';
            $this->assertSame($key, $screen->getAttribute('data-screen'));
            $this->assertFileExists(public_path($path));
            [$width, $height] = getimagesize(public_path($path));
            $cssWidth = (int) $xpath->evaluate('string(.//img/@width)', $screen);
            $cssHeight = (int) $xpath->evaluate('string(.//img/@height)', $screen);
            $this->assertSame($width * $cssHeight, $height * $cssWidth, $key);
            $this->assertSame(asset($path), $xpath->evaluate('string(.//img/@src)', $screen));
            if (in_array($key, ['asset', 'connections', 'target'], true)) {
                foreach (['btc', 'ltc', 'eth', 'erc20'] as $asset) {
                    $variant = public_path("images/wallet-tutorial/{$key}-{$asset}.png");
                    $this->assertFileExists($variant);
                    $this->assertSame([$width, $height], array_slice(getimagesize($variant), 0, 2), $variant);
                }
            }
            $this->assertSame($steps[$key]['title'], $xpath->evaluate('string(.//img/@alt)', $screen));
            $instructions = $steps[$key]['instructions'];
            $this->assertCount(count($instructions), $xpath->query('.//*[@data-pin]', $screen), $key);
            $this->assertCount(count($instructions), $xpath->query('.//ol/li', $screen), $key);
        }
    }

    public function test_asset_walkthroughs_share_setup_and_show_only_applicable_manual_sweep_steps(): void
    {
        $this->signInForWalletGuide('merchant', 'zh_CN');

        $tutorial = Livewire::test(WalletTutorial::class)->assertOk();
        $paths = $tutorial->viewData('paths');

        $this->assertSame(['source', 'main-access', 'trx', 'trx-query', 'trx-status', 'trx-stake', 'manual', 'top-up', 'history', 'transfer', 'trx-recover', 'trx-reclaim'], $paths['trc20']['manual']);
        $this->assertSame(['source', 'main-access', 'erc20-fee', 'erc20-setup', 'erc20-sponsor', 'erc20-revoke', 'erc20-cleared', 'erc20-legacy', 'erc20-fund', 'erc20-history', 'erc20-transfer', 'erc20-recover', 'erc20-refund'], $paths['erc20']['manual']);
        $this->assertSame(['source', 'main-access', 'eth-setup', 'eth-preview'], $paths['eth']['manual']);
        $this->assertSame(['overview', 'asset', 'connections', 'target'], array_slice($paths['btc']['setup'], -4));
        $this->assertSame(['local-scan', 'local-results', 'detail'], $paths['btc']['local']);
        $this->assertSame(['report', 'security', 'locked'], $paths['btc']['safety']);
        $this->assertSame(['menu', 'web-pair', 'agent-pair', 'settings', 'pair', 'pair-review', 'sync', 'device', 'paid', 'check'], $paths['btc']['pairing']);
        $visited = [];
        foreach ($paths as $asset => $path) {
            $this->assertSame(['setup', 'local', 'import', 'pairing', 'manual', 'safety'], array_keys($path));
            $this->assertSame(array_keys(__('wallet_tutorial.chapters')), array_keys($path));
            foreach (['setup', 'local', 'import', 'pairing', 'safety'] as $chapter) {
                $this->assertSame($paths['trc20'][$chapter], $path[$chapter]);
            }
            $steps = array_merge(...array_values($path));
            foreach (array_keys(__('wallet_tutorial.routes')) as $target) {
                $this->assertContains($target, $steps, $asset);
            }
            foreach ($tutorial->viewData('shortcuts') as $source => $target) {
                if (in_array($source, $steps, true)) {
                    $this->assertContains($target, $steps);
                    $this->assertNotEmpty(__("wallet_tutorial.steps.{$source}")['skip']);
                }
            }
            $this->assertSame($steps, array_unique($steps), $asset);
            $visited = array_merge($visited, $steps);
        }
        foreach (['btc', 'ltc'] as $asset) {
            $this->assertSame(['source', 'main-access', 'utxo-select', 'utxo-setup', $asset.'-preview', 'utxo-history'], $paths[$asset]['manual']);
        }
        $this->assertEqualsCanonicalizing(array_keys($tutorial->viewData('screens')), array_unique($visited));
    }

    public function test_direct_wallet_tutorial_access_requires_an_active_account_with_payment_method_access(): void
    {
        $panel = Filament::getPanel('admin');
        $url = PaymentMethodResource::getUrl('wallet-tutorial', panel: 'admin');
        $this->get($url)->assertRedirect($panel->getLoginUrl());

        $agent = User::factory()->create(['merchant_id' => null, 'status' => true, 'is_super_admin' => false]);
        $this->actingAs($agent)->get($url)->assertForbidden();

        $disabled = User::factory()->create(['merchant_id' => null, 'status' => false, 'is_super_admin' => true]);
        $this->actingAs($disabled)->get($url)->assertForbidden();
    }

    #[TestWith(['merchant', 'archive', '', 'linux-x64'])]
    #[TestWith(['agent', 'manifest', '.json', 'linux-x64'])]
    #[TestWith(['super', 'signature', '.sig', 'linux-x64'])]
    #[TestWith(['merchant', 'archive', '', 'win32-x64'])]
    #[TestWith(['merchant', 'archive', '', 'win32-x64', 'en'])]
    #[TestWith(['agent', 'manifest', '.json', 'win32-x64'])]
    #[TestWith(['super', 'signature', '.sig', 'win32-x64'])]
    #[TestWith(['merchant', 'archive', '', 'darwin-arm64'])]
    #[TestWith(['merchant', 'archive', '', 'darwin-arm64', 'en'])]
    #[TestWith(['agent', 'manifest', '.json', 'darwin-arm64'])]
    #[TestWith(['super', 'signature', '.sig', 'darwin-arm64'])]
    public function test_guide_links_to_private_current_release_in_the_authorized_panel(
        string $role, string $part, string $suffix, string $platform, string $locale = 'zh_CN',
    ): void {
        $this->signInForWalletGuide($role, $locale);
        $panel = Filament::getCurrentPanel();

        $archive = WalletReleaseManifest::filename('1.2.3', $platform);
        $disk = Storage::fake('wallet-download');
        $disk->put($archive.$suffix, 'fixture');
        $service = $this->mock(WalletReleaseService::class);
        $service->shouldReceive('buildStatus')->with('1.2.3')->andReturn('published');
        $service->shouldReceive('current')->andReturn([
            'version' => '1.2.3',
            'platforms' => [
                $platform => ['file' => $archive, 'bytes' => 7, 'sha256' => hash('sha256', 'fixture')],
            ],
        ]);
        $service->shouldReceive('downloadPath')->once()->with('1.2.3', $platform, $part)->andReturn($disk->path($archive.$suffix));

        $parameters = ['version' => '1.2.3', 'platform' => $platform];
        $view = $this->guide();
        $view->assertSee('v1.2.3')->assertSee(hash('sha256', 'fixture'))->assertDontSee('wallet_access_ui.guide.')
            ->assertSee('Ed25519')->assertSee('npm run verify:release');
        $unavailable = __('wallet_access_ui.guide.release.unavailable', ['platform' => 'Windows x64']);
        $windowsHint = __('wallet_access_ui.guide.release.windows_verify');
        if ($platform === 'win32-x64') {
            $view->assertSee(__('wallet_access_ui.guide.release.archive', ['platform' => 'Windows x64']))
                ->assertSee($windowsHint)->assertDontSee($unavailable)
                ->assertSee($locale === 'en' ? 'self-signed certificate' : '自签名证书')
                ->assertSee($locale === 'en' ? 'certificate fingerprint' : '证书指纹')
                ->assertSee(".\\{$archive}")
                ->assertSee('Get-FileHash -LiteralPath')->assertSee('Get-AuthenticodeSignature -LiteralPath')
                ->assertSee('GetRawCertData()')->assertSee('Get-FileHash -InputStream');
        } else {
            $view->assertSee($unavailable)->assertDontSee('/win32-x64/')->assertDontSee($windowsHint)
                ->assertDontSee('Get-AuthenticodeSignature');
        }
        $macLabel = 'macOS (Apple Silicon)';
        $macUnavailable = __('wallet_access_ui.guide.release.unavailable', ['platform' => $macLabel]);
        if ($platform === 'darwin-arm64') {
            $view->assertSee(__('wallet_access_ui.guide.release.archive', ['platform' => $macLabel]))
                ->assertDontSee($macUnavailable)
                ->assertSeeInOrder([
                    'macOS 13', 'Ad Hoc', $locale === 'en' ? 'not notarized' : '未经 Apple 公证',
                    'Ed25519', 'SHA-256', $locale === 'en' ? 'encrypted backup' : '加密备份',
                    $locale === 'en' ? 'pending transactions' : '在途交易', $locale === 'en' ? 'Keychain' : '钥匙串',
                    'SSCPay Wallet.app', $locale === 'en' ? 'Applications' : '应用程序',
                    $locale === 'en' ? 'stop and contact your administrator' : '停止操作并联系管理员',
                ]);
        } else {
            $view->assertSee($macUnavailable)->assertDontSee('/darwin-arm64/')->assertDontSee('Ad Hoc')->assertDontSee('SSCPay Wallet.app');
        }
        if ($platform === 'linux-x64') {
            $view->assertSee(__('wallet_access_ui.guide.release.archive', ['platform' => 'Linux x64']));
        }
        foreach (['archive', 'manifest', 'signature'] as $link) {
            $view->assertSeeHtml('href="'.$panel->route('wallet.download', $parameters + ['part' => $link]).'"');
        }

        $response = $this->get($panel->route('wallet.download', $parameters + ['part' => $part]))
            ->assertOk()->assertDownload($archive.$suffix)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($disk->path($archive.$suffix), $response->getFile()->getPathname());
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    #[TestWith(['zh_CN', 'waiting'])]
    #[TestWith(['en', 'sync_failed'])]
    public function test_test_channel_displays_the_build_status_and_serves_the_full_tree_version(string $locale, string $state): void
    {
        $this->signInForWalletGuide('merchant', $locale);
        config(['wallet-release.channel' => 'dev']);
        $version = '0.9.1-dev.'.str_repeat('a', 40);
        $platform = 'darwin-arm64';
        $archive = WalletReleaseManifest::filename($version, $platform);
        $disk = Storage::fake('wallet-download');
        $disk->put($archive, 'fixture');
        $service = $this->mock(WalletReleaseService::class);
        $service->shouldReceive('buildStatus')->with($version)->andReturn($state);
        $service->shouldReceive('current')->andReturn([
            'version' => $version, 'platforms' => [
                $platform => ['file' => $archive, 'bytes' => 7, 'sha256' => hash('sha256', 'fixture')],
            ],
        ]);
        $service->shouldReceive('downloadPath')->once()->with($version, $platform, 'archive')->andReturn($disk->path($archive));
        $panel = Filament::getCurrentPanel();
        $url = $panel->route('wallet.download', [$version, $platform, 'archive']);
        $this->guide()->assertSee($version)->assertSee('SSCPay Wallet Dev.app')
            ->assertSee(__('wallet_access_ui.guide.dev_status'))->assertSee(__('wallet_access_ui.guide.release.state.'.$state))
            ->assertSeeHtml('href="'.$url.'"')->assertDontSee('wallet_access_ui.guide.');
        $this->get($url)->assertOk()->assertDownload($archive);
        $this->get($panel->route('wallet.download', [$version.'z', $platform, 'archive']))->assertNotFound();
    }

    public function test_unavailable_release_has_no_links_and_stale_or_invalid_downloads_return_not_found(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        $this->actingAs(User::factory()->create(['status' => true, 'is_super_admin' => true]));
        $service = $this->mock(WalletReleaseService::class);
        $service->shouldReceive('current')->andReturnNull();
        $service->shouldReceive('buildStatus')->with(null)->andReturn('disabled');
        $service->shouldReceive('downloadPath')->once()->with('1.2.3', 'linux-x64', 'archive')->andReturnNull();

        $this->guide()->assertSee(__('wallet_access_ui.guide.release.empty'))->assertDontSee('/wallet/download/');
        $this->get($panel->route('wallet.download', ['1.2.3', 'linux-x64', 'archive']))->assertNotFound();
        $this->get($panel->route('wallet.download', ['1.2.3', 'linux-x64', 'other']))->assertNotFound();
        $this->get($panel->route('wallet.download', ['1.2.3', 'unknown', 'archive']))->assertNotFound();
    }

    #[TestWith(['linux-x64'])]
    #[TestWith(['win32-x64'])]
    #[TestWith(['darwin-arm64'])]
    public function test_guest_observer_and_unauthorized_accounts_cannot_download(string $platform): void
    {
        $this->mock(WalletReleaseService::class)->shouldNotReceive('downloadPath');
        $panel = Filament::getPanel('admin');
        $url = $panel->route('wallet.download', ['1.2.3', $platform, 'archive']);
        $this->get($url)->assertRedirect($panel->getLoginUrl());

        $observer = Observer::create([
            'name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => bcrypt('secret'),
            'status' => true, 'amount_display_ratio' => '50.00',
        ]);
        $this->actingAs($observer, 'observer')->get($url)->assertRedirect($panel->getLoginUrl());

        $agent = User::factory()->create(['merchant_id' => null, 'status' => true, 'is_super_admin' => false]);
        $this->actingAs($agent, 'web')->get($url)->assertForbidden();
        $disabled = User::factory()->create(['merchant_id' => null, 'status' => false, 'is_super_admin' => true]);
        $this->actingAs($disabled, 'web')->get($url)->assertForbidden();
        $merchant = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true, 'is_super_admin' => false]);
        $merchant->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $this->actingAs($merchant, 'web')->get($url)->assertForbidden();
    }

    private function signInForWalletGuide(string $role, string $locale): void
    {
        $this->app->setLocale($locale);
        Filament::setCurrentPanel($role === 'merchant' ? 'merchant' : 'admin');
        $user = User::factory()->create([
            'merchant_id' => $role === 'merchant' ? $this->merchant->id : null,
            'status' => true,
            'is_super_admin' => $role === 'super',
        ]);
        $user->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $this->actingAs($user);
    }

    private function guide(): TestView
    {
        $page = Livewire::test(ListPaymentMethods::class)->mountAction('walletSweepGuide')->assertActionMounted('walletSweepGuide');

        return new TestView($page->instance()->getMountedAction()->getModalContent());
    }
}
