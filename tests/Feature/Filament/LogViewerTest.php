<?php

namespace Tests\Feature\Filament;

use AchyutN\FilamentLogViewer\Contracts\LogParser;
use AchyutN\FilamentLogViewer\Contracts\LogProvider;
use AchyutN\FilamentLogViewer\Contracts\StackTraceParser;
use AchyutN\FilamentLogViewer\LogTable;
use App\Filament\Pages\LogViewer;
use App\Filament\Support\RecentLogProvider;
use App\Models\User;
use DateTimeImmutable;
use Filament\Facades\Filament;
use Generator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class LogViewerTest extends TestCase
{
    private ?string $logDirectory = null;

    protected function tearDown(): void
    {
        if ($this->logDirectory !== null) {
            (new Filesystem)->deleteDirectory($this->logDirectory);
        }

        parent::tearDown();
    }

    public function test_logs_are_read_without_loading_or_writing_the_shared_parsed_row_cache(): void
    {
        $provider = $this->provider();
        $this->writeLog('current.log', $this->logLine('2026-10-22 10:00:00', 'current entry'));
        config()->set('filament-log-viewer.disable_cache', false);
        Cache::shouldReceive('get')->never();
        Cache::shouldReceive('forever')->never();

        $rows = $provider->getRows();

        $this->assertSame(['current entry'], array_column($rows, 'message'));
    }

    public function test_an_empty_log_directory_has_no_rows_files_or_counts(): void
    {
        $provider = $this->provider();

        $this->assertSame([], $provider->getRows());
        $this->assertSame([], $provider->getFiles());
        $this->assertNull($provider->getCount());
    }

    public function test_source_budget_prefers_recent_files_and_reads_the_tail_with_remaining_bytes(): void
    {
        $provider = $this->provider();
        $this->writeLog('old-small.log', $this->paddedLog('small', 512 * 1024), 1000);
        $this->writeLog('middle.log', $this->paddedLog('middle head', 1024 * 1024)
            .$this->logLine('2026-10-22 10:01:00', 'middle tail'), 2000);
        $this->writeLog('newest.log', $this->paddedLog('newest', 1536 * 1024), 3000);

        $this->assertSame(['middle tail', 'newest'], array_column($provider->getRows(), 'message'));
    }

    public function test_the_latest_thousand_entries_are_retained_across_files_with_unordered_dates(): void
    {
        $provider = $this->provider();
        $baseDate = new DateTimeImmutable('2026-10-22 00:00:00');
        $indices = array_merge(range(1100, 1199), range(0, 1099));
        $lines = array_map(
            fn (int $index): string => $this->logLine($baseDate->modify("+{$index} seconds")->format('Y-m-d H:i:s'), "entry-{$index}"),
            $indices,
        );
        $this->writeLog('newer-file.log', implode('', array_slice($lines, 0, 600)), 2000);
        $this->writeLog('older-file.log', implode('', array_slice($lines, 600)), 1000);

        $rows = $provider->getRows();

        $this->assertCount(1000, $rows);
        $this->assertSame(
            array_map(fn (int $index): string => "entry-{$index}", range(1199, 200)),
            array_column($rows, 'message'),
        );
    }

    public function test_refresh_reloads_new_log_entries(): void
    {
        $provider = $this->provider();
        $firstLine = $this->logLine('2026-10-22 10:00:00', 'first');
        $this->writeLog('current.log', $firstLine);
        $this->assertSame(['first'], array_column($provider->getRows(), 'message'));
        $this->writeLog('current.log', $firstLine.$this->logLine('2026-10-22 10:01:00', 'second'));

        $this->assertSame(['first'], array_column($provider->getRows(), 'message'));
        $this->assertSame(['second', 'first'], array_column($provider->getRows(true), 'message'));
    }

    public function test_growth_during_parsing_is_deferred_until_refresh_and_temporary_snapshots_are_removed(): void
    {
        $parser = new class(app(LogParser::class), $this->logLine('2026-10-22 10:01:00', 'second')) implements LogParser
        {
            public string $sourcePath;

            /** @var list<string> */
            public array $snapshotPaths = [];

            private bool $hasAppended = false;

            public function __construct(private readonly LogParser $parser, private readonly string $appendedLine) {}

            public function parse(string $filePath, string $fileName): Generator
            {
                $this->snapshotPaths[] = $filePath;

                if (! $this->hasAppended) {
                    file_put_contents($this->sourcePath, $this->appendedLine, FILE_APPEND);
                    clearstatcache(true, $this->sourcePath);
                    $this->hasAppended = true;
                }

                yield from $this->parser->parse($filePath, $fileName);
            }

            public function isMailEntry(string $message): bool
            {
                return $this->parser->isMailEntry($message);
            }
        };
        $provider = $this->provider($parser);
        $parser->sourcePath = $this->logDirectory.'/current.log';
        $this->writeLog('current.log', $this->logLine('2026-10-22 10:00:00', 'first'));

        $this->assertSame(['first'], array_column($provider->getRows(), 'message'));
        $this->assertNotSame($parser->sourcePath, $parser->snapshotPaths[0]);
        $this->assertFileDoesNotExist($parser->snapshotPaths[0]);
        $this->assertSame(['second', 'first'], array_column($provider->getRows(true), 'message'));
        $this->assertCount(2, $parser->snapshotPaths);
        $this->assertFileDoesNotExist($parser->snapshotPaths[1]);
        $this->assertFileExists($parser->sourcePath);
    }

    public function test_large_log_tails_keep_complete_entries_without_partial_stacks(): void
    {
        $provider = $this->provider();
        $this->writeLog('active.log', $this->paddedLog('old head', RecentLogProvider::MAX_SOURCE_BYTES)
            .str_repeat('old stack continuation', 12)."\n"
            .$this->logLine('2026-10-22 10:01:00', 'recent entry')
            ."recent stack continuation\n"
            .$this->logLine('2026-10-22 10:02:00', 'partial entry')
            .'partial stack');

        $rows = $provider->getRows();

        $this->assertSame(['recent entry'."\n".'recent stack continuation'], array_column($rows, 'message'));
        $this->assertSame(['active.log' => 'active.log'], $provider->getFilesForFilter());
        $this->assertSame([], $provider->getFiles());
    }

    public function test_single_file_limit_caps_tail_reads(): void
    {
        $provider = $this->provider();
        config()->set('filament-log-viewer.max_log_file_size', 1);
        $this->writeLog('active.log', $this->paddedLog('old head', 1024)
            .$this->logLine('2026-10-22 10:01:00', 'recent entry'));

        $this->assertSame(['recent entry'], array_column($provider->getRows(), 'message'));
    }

    public function test_date_filter_includes_the_whole_end_date(): void
    {
        $this->app->instance(LogProvider::class, $this->provider());
        $this->writeLog('current.log', $this->logLine('2026-10-21 23:59:59', 'before range')
            .$this->logLine('2026-10-22 00:00:00', 'first in range')
            .$this->logLine('2026-10-22 23:59:59', 'last in range')
            .$this->logLine('2026-10-23 00:00:00', 'after range'));
        $this->writeLog('another.log', $this->logLine('2026-10-22 12:00:00', 'other log in range'));
        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();
        $this->actingAs(User::factory()->make(['is_super_admin' => true, 'status' => true]));

        Livewire::test(LogViewer::class)
            ->filterTable('date', ['from' => '2026-10-22', 'until' => '2026-10-22'])
            ->assertSee('first in range')
            ->assertSee('last in range')
            ->assertDontSee('before range')
            ->assertDontSee('after range')
            ->assertSee('other log in range')
            ->assertSeeHtml('data-order-header-filter="file"')
            ->call('applyOrderHeaderFilter', 'file', 'current.log')
            ->assertSee('last in range')
            ->assertDontSee('other log in range');
    }

    public function test_search_matches_log_messages_and_complete_order_numbers_in_context(): void
    {
        $this->app->instance(LogProvider::class, $this->provider());
        $this->app->setLocale('zh_CN');
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->make(['is_super_admin' => true, 'status' => true]));

        $this->writeLog('current.log', $this->logLine('2026-10-22 10:00:00', 'Order ORD-123 processed')
            .$this->logLine('2026-10-22 10:01:00', 'Order from context {"order_no":"ORD-123"}')
            .$this->logLine('2026-10-22 10:02:00', 'Merchant order from context {"gateway":{"orders":[{"merchant_order_no":"Ord-123"}]}}')
            .$this->logLine('2026-10-22 10:03:00', 'Different order {"gateway":{"order_no":"ORD-1234"}}')
            .$this->logLine('2026-10-22 10:04:00', 'Different context field {"request_id":"ORD-123"}')
            .$this->logLine('2026-10-22 10:05:00', 'Outside selected level {"order_no":"ORD-123"}')
            .$this->logLine('2026-10-22 10:08:00', 'System order from nested context {"gateway":{"order_no":"ORD-123"}}')
            ."[2026-10-23 10:00:00] testing.ERROR: Outside selected date {\"order_no\":\"ORD-123\"}\n"
            ."[2026-10-22 10:06:00] testing.ERROR: Failure in selected file {\"order_no\":\"ORD-123\"}\n");
        $this->writeLog('other.log', "[2026-10-22 10:07:00] testing.ERROR: Outside selected file {\"order_no\":\"ORD-123\"}\n");

        Livewire::test(LogViewer::class)
            ->assertSeeHtml('placeholder="搜索日志内容或订单号"')
            ->searchTable('  ord-123  ')
            ->assertSee('Order ORD-123 processed')
            ->assertSee('Order from context')
            ->assertSee('Merchant order from context')
            ->assertSee('System order from nested context')
            ->assertDontSee('Different order')
            ->assertDontSee('Different context field')
            ->searchTable('ord-12')
            ->assertSee('Order ORD-123 processed')
            ->assertDontSee('Order from context')
            ->assertDontSee('Merchant order from context')
            ->searchTable('ord-123')
            ->filterTable('date', ['from' => '2026-10-22', 'until' => '2026-10-22'])
            ->filterTable('file', 'current.log')
            ->set('activeTab', 'error')
            ->assertSee('Failure in selected file')
            ->assertDontSee('Outside selected date')
            ->assertDontSee('Outside selected file')
            ->assertDontSee('Outside selected level');
    }

    public function test_order_log_link_matches_a_complete_system_order_number(): void
    {
        $this->app->instance(LogProvider::class, $this->provider());
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->make(['is_super_admin' => true, 'status' => true]));
        $this->writeLog('current.log', $this->logLine('2026-10-22 10:00:00', 'Processed (ORD-123) from the queue')
            .$this->logLine('2026-10-22 10:01:00', 'Nested system reference {"data":{"order_no":"ORD-123"}}')
            .$this->logLine('2026-10-22 10:02:00', 'Merchant reference {"merchant_order_no":"ORD-123"}')
            .$this->logLine('2026-10-22 10:03:00', 'Another order ORD-1234 was processed'));

        Livewire::withQueryParams(['order' => 'ORD-123'])->test(LogViewer::class)
            ->assertSee('Processed (ORD-123) from the queue')
            ->assertSee('Nested system reference')
            ->assertDontSee('Merchant reference')
            ->assertDontSee('Another order ORD-1234 was processed');
    }

    public function test_existing_delete_setting_controls_clear_actions(): void
    {
        config()->set('filament-log-viewer.enable_delete', true);
        config()->set('filament-log-viewer.truncate_on_clear', true);
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->make(['is_super_admin' => true, 'status' => true]));
        $this->app->instance(LogProvider::class, $this->provider());
        $this->writeLog('first.log', $this->logLine('2026-10-22 10:00:00', 'first entry'));
        $this->writeLog('second.log', $this->logLine('2026-10-22 10:01:00', 'second entry'));

        Livewire::test(LogViewer::class)
            ->assertActionVisible('clear')
            ->assertActionVisible('clear-file-first-log')
            ->callAction('clear-file-first-log');

        $this->assertSame('', file_get_contents($this->logDirectory.'/first.log'));
        $this->assertStringContainsString('second entry', file_get_contents($this->logDirectory.'/second.log'));

        config()->set('filament-log-viewer.enable_delete', false);

        Livewire::test(LogViewer::class)->assertActionHidden('clear');
    }

    public function test_only_the_admin_panel_registers_the_bounded_log_viewer(): void
    {
        $admin = Filament::getPanel('admin');
        $merchant = Filament::getPanel('merchant');
        $plugin = $admin->getPlugin('filament-log-viewer');

        $this->assertSame(RecentLogProvider::class, $plugin->getProviderClass());
        $this->assertSame(LogViewer::class, $plugin->getPageClass());
        $this->assertContains(LogViewer::class, $admin->getPages());
        $this->assertNotContains(LogTable::class, $admin->getPages());
        $this->assertFalse($merchant->hasPlugin('filament-log-viewer'));
        $this->assertNotContains(LogViewer::class, $merchant->getPages());
    }

    public function test_the_log_viewer_remains_restricted_to_super_admins(): void
    {
        Filament::setCurrentPanel('admin');
        $this->assertFalse(LogViewer::canAccess());

        $this->actingAs(User::factory()->make(['is_super_admin' => false, 'status' => true]));
        $this->assertFalse(LogViewer::canAccess());

        $this->actingAs(User::factory()->make(['is_super_admin' => true, 'status' => true]));
        $this->assertTrue(LogViewer::canAccess());
    }

    private function provider(?LogParser $parser = null): RecentLogProvider
    {
        $this->logDirectory = sys_get_temp_dir().'/log-viewer-test-'.bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        config()->set('filament-log-viewer.max_log_file_size', 2048);

        return new class($parser ?? app(LogParser::class), app(StackTraceParser::class), $this->logDirectory) extends RecentLogProvider
        {
            public function __construct(LogParser $parser, StackTraceParser $stackTraceParser, private readonly string $directory)
            {
                parent::__construct($parser, $stackTraceParser);
            }

            protected function getLogFilePath(): string
            {
                return $this->directory;
            }
        };
    }

    private function writeLog(string $name, string $contents, ?int $modifiedAt = null): void
    {
        $path = $this->logDirectory.'/'.$name;
        file_put_contents($path, $contents);

        if ($modifiedAt !== null) {
            touch($path, $modifiedAt);
        }

        clearstatcache(true, $path);
    }

    private function logLine(string $date, string $message): string
    {
        return "[{$date}] testing.INFO: {$message}\n";
    }

    private function paddedLog(string $message, int $bytes): string
    {
        return str_pad(rtrim($this->logLine('2026-10-22 10:00:00', $message), "\n"), $bytes - 1)."\n";
    }
}
