<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\WalletRelease;
use App\Models\User;
use App\Services\WalletReleaseService;
use App\Services\WalletReleaseUpload;
use App\Support\WalletReleaseManifest;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ZipArchive;

class WalletReleaseUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $directory;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Filament::setCurrentPanel('admin');
        $this->directory = sys_get_temp_dir().'/wallet-upload-'.Str::uuid();
        File::makeDirectory($this->directory, 0700);
        $pair = sodium_crypto_sign_keypair();
        $this->key = sodium_crypto_sign_secretkey($pair);
        config([
            'wallet-release.channel' => 'main',
            'wallet-release.branch' => 'main',
            'wallet-release.public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'wallet-release.directory' => $this->directory.'/releases',
            'wallet-release.package' => $this->directory.'/package.json',
        ]);
        $this->deploy('1.2.3');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_the_page_and_upload_are_restricted_to_enabled_platform_super_admins(): void
    {
        $this->assertFalse(Route::has('filament.merchant.pages.wallet-release'));
        $this->assertFalse(Route::has('filament.merchant.wallet.upload'));
        $this->get(WalletRelease::getUrl())->assertRedirect();
        $this->postJson(route('filament.admin.wallet.upload'))->assertUnauthorized();

        foreach ([[false, true], [true, false]] as [$super, $enabled]) {
            $this->actingAs(User::factory()->create(['status' => $enabled, 'is_super_admin' => $super]));
            $this->get(WalletRelease::getUrl())->assertForbidden();
            $this->postJson(route('filament.admin.wallet.upload'))->assertForbidden();
        }
        $this->assertDirectoryDoesNotExist($this->directory.'/releases');
    }

    #[TestWith(['zh_CN', '钱包版本发布'])]
    #[TestWith(['en', 'Wallet releases'])]
    public function test_the_page_offers_only_the_deployed_channel_in_the_users_language(string $locale, string $title): void
    {
        $this->actingAs($this->admin($locale));
        app()->setLocale($locale);
        $tree = str_repeat('b', 40);
        config(['wallet-release.channel' => 'dev', 'wallet-release.branch' => 'dev', 'wallet-release.tree' => $tree]);

        $this->get(WalletRelease::getUrl())->assertOk()->assertSeeText($title)
            ->assertSeeText("sscpay-wallet-signed-1.2.3-dev.$tree.zip")
            ->assertSeeText('npm run release -- dev')->assertDontSee('wallet_release.');
        config(['wallet-release.public_key' => '']);
        $this->get(WalletRelease::getUrl())->assertOk()->assertSeeText(__('wallet_release.disabled'))
            ->assertDontSeeHtml('data-wallet-release');
    }

    public function test_only_the_owner_can_complete_a_chunked_upload_and_publish_verified_downloads(): void
    {
        $owner = $this->admin();
        $this->actingAs($owner);
        $zip = $this->bundle('1.2.3', large: true);
        $id = (string) Str::uuid();
        $offset = WalletReleaseUpload::CHUNK_BYTES;

        $this->sendChunk($zip, $id, $offset)->assertConflict();
        $this->sendChunk($zip, $id)->assertOk()->assertJsonPath('offset', $offset);
        $this->assertNull(app(WalletReleaseService::class)->current());
        $this->actingAs($this->admin());
        $this->sendChunk($zip, $id, $offset)->assertConflict();
        $this->actingAs($owner);
        $lock = fopen($this->directory.'/releases/.sync.lock', 'c');
        try {
            flock($lock, LOCK_EX);
            $this->sendChunk($zip, $id, $offset)->assertConflict()->assertJsonPath('status', 'busy');
        } finally {
            fclose($lock);
        }
        $this->sendChunk($zip, $id, $offset)->assertOk()->assertJsonPath('status', 'published')
            ->assertSessionHas('wallet_published', '1.2.3');

        $this->get(WalletRelease::getUrl())->assertOk()->assertDontSeeHtml('data-wallet-release')
            ->assertSeeText('SSCPay-Wallet-1.2.3-win32-x64.exe');
        $this->get(route('filament.admin.wallet.download', ['1.2.3', 'linux-x64', 'archive']))
            ->assertOk()->assertDownload('SSCPay-Wallet-1.2.3-linux-x64.tar.gz');
        $this->sendChunk($zip, $id)->assertConflict()->assertJsonPath('status', 'unchanged');
        $this->assertSame([], glob($this->directory.'/releases/.uploads/*.part'));
        Http::assertNothingSent();
    }

    public function test_retrying_a_lost_intermediate_response_only_accepts_identical_bytes(): void
    {
        $this->actingAs($this->admin());
        $id = (string) Str::uuid();
        $offset = WalletReleaseUpload::CHUNK_BYTES;
        $zip = "PK\x03\x04".str_repeat('x', 2 * $offset);
        $this->sendChunk($zip, $id)->assertOk();
        $this->sendChunk($zip, $id, $offset)->assertOk();

        $this->sendChunk($zip, $id, $offset)->assertOk()->assertJsonPath('offset', 2 * $offset);
        $zip[$offset] = 'y';
        $this->sendChunk($zip, $id, $offset)->assertConflict()->assertJsonPath('status', 'out_of_order');
    }

    public function test_version_changes_and_invalid_signatures_cannot_replace_the_previous_release(): void
    {
        $this->actingAs($this->admin());
        $zip = $this->bundle('1.2.3');
        $this->sendChunk($zip, (string) Str::uuid())->assertOk();
        $this->deploy('1.2.4');

        $this->sendChunk($zip, (string) Str::uuid())->assertConflict()->assertJsonPath('status', 'deferred');
        $tampered = $this->bundle('1.2.4', tampered: true);
        $this->sendChunk($tampered, (string) Str::uuid(), version: '1.2.4')->assertUnprocessable()
            ->assertExactJson(['status' => 'invalid']);

        $this->assertSame('1.2.3', app(WalletReleaseService::class)->current(true)['version']);
        $this->assertSame([], glob($this->directory.'/releases/.uploads/*.part'));
        $this->assertDirectoryDoesNotExist($this->directory.'/releases/1.2.4');
    }

    public function test_invalid_chunks_are_rejected_and_abandoned_uploads_expire(): void
    {
        $this->actingAs($this->admin());
        $this->sendChunk('not zip', (string) Str::uuid())->assertUnprocessable();
        $this->sendChunk('PK', '../upload')->assertJsonValidationErrors('upload');
        $this->postJson(route('filament.admin.wallet.upload'), ['size' => 1073741825])
            ->assertUnprocessable()->assertJsonValidationErrors(['size', 'chunk']);

        $zip = $this->bundle('1.2.3', large: true);
        $this->sendChunk($zip, (string) Str::uuid())->assertOk();
        $this->sendChunk($zip, (string) Str::uuid())->assertOk();
        app(WalletReleaseUpload::class)->prune();
        $this->assertCount(1, glob($this->directory.'/releases/.uploads/*.part'));
        $this->travel(3)->hours();
        app(WalletReleaseUpload::class)->prune();
        $this->assertSame([], glob($this->directory.'/releases/.uploads/*.part'));
    }

    private function deploy(string $version): void
    {
        File::put($this->directory.'/package.json', json_encode(['name' => 'sscpay-wallet', 'version' => $version], JSON_THROW_ON_ERROR));
    }

    private function admin(string $locale = 'zh_CN'): User
    {
        return User::factory()->create(['is_super_admin' => true, 'status' => true, 'language_code' => $locale]);
    }

    private function sendChunk(string $zip, string $upload, int $offset = 0, string $version = '1.2.3'): TestResponse
    {
        $bytes = substr($zip, $offset, WalletReleaseUpload::CHUNK_BYTES);

        return $this->post(route('filament.admin.wallet.upload'), [
            'upload' => $upload, 'version' => $version, 'offset' => (string) $offset, 'size' => (string) strlen($zip),
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $bytes),
        ], ['Accept' => 'application/json']);
    }

    private function bundle(string $version, bool $large = false, bool $tampered = false): string
    {
        $zip = new ZipArchive;
        $path = $this->directory.'/bundle.zip';
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (array_keys(WalletReleaseManifest::PLATFORMS) as $platform) {
            $file = WalletReleaseManifest::filename($version, $platform);
            $data = $large && $platform === 'linux-x64' ? str_repeat('s', WalletReleaseUpload::CHUNK_BYTES) : $platform;
            $json = str_replace("\n    ", "\n  ", json_encode([
                'format' => 'sscpay-wallet-release-v1', 'version' => $version, 'platform' => $platform,
                'file' => $file, 'bytes' => strlen($data), 'sha256' => hash('sha256', $data),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))."\n";
            $zip->addFromString($file, $data);
            $zip->setCompressionName($file, ZipArchive::CM_STORE);
            $zip->addFromString($file.'.json', $json);
            $zip->addFromString($file.'.sig', sodium_crypto_sign_detached($json.($tampered ? '!' : ''), $this->key));
        }
        $zip->close();

        return File::get($path);
    }
}
