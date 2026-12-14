<?php

namespace App\Filament\Support;

use AchyutN\FilamentLogViewer\Contracts\LogParser;
use AchyutN\FilamentLogViewer\Contracts\LogProvider;
use AchyutN\FilamentLogViewer\Contracts\StackTraceParser;
use AchyutN\FilamentLogViewer\Providers\LocalLogProvider;
use Generator;
use RuntimeException;
use SplMinHeap;

/**
 * @phpstan-import-type LogRow from LogProvider
 */
class RecentLogProvider extends LocalLogProvider
{
    public const MAX_SOURCE_BYTES = 2 * 1024 * 1024;

    public const MAX_ROWS = 1000;

    public function __construct(
        private readonly LogParser $parser,
        StackTraceParser $stackTraceParser,
    ) {
        parent::__construct($parser, $stackTraceParser);
    }

    /** @return list<string> */
    public function getFiles(): array
    {
        // Preserve the plugin's size limit for clearing files, including when their tails are visible.
        return array_values(array_intersect(parent::getFiles(), $this->getAllLogFiles()));
    }

    /** @return list<LogRow> */
    protected function getCachedRows(): array
    {
        return $this->parseAll();
    }

    /** @return list<LogRow> */
    protected function parseAll(): array
    {
        $directory = $this->getLogFilePath();
        $files = [];
        foreach ($this->getNestedFiles($directory) as $file) {
            $path = $directory.DIRECTORY_SEPARATOR.$file;
            $modified = @filemtime($path);
            if ($modified !== false) {
                $files[] = ['path' => $path, 'name' => $file, 'modified' => $modified];
            }
        }

        usort($files, fn (array $a, array $b): int => ($b['modified'] <=> $a['modified']) ?: strcmp($a['name'], $b['name']));

        /** @var SplMinHeap<array{string, int, LogRow}> $recentRows */
        $recentRows = new SplMinHeap;
        $remainingBytes = self::MAX_SOURCE_BYTES;
        $maxFileBytes = config()->integer('filament-log-viewer.max_log_file_size', 2048) * 1024;
        $sequence = 0;

        foreach ($files as $file) {
            if ($remainingBytes <= 0) {
                break;
            }

            foreach ($this->parseSnapshot($file['path'], $file['name'], $remainingBytes, $maxFileBytes) as $row) {
                $recentRows->insert([$row['date'], $sequence++, $row]);
                if ($recentRows->count() > self::MAX_ROWS) {
                    $recentRows->extract();
                }
            }
        }

        $rows = [];
        foreach ($recentRows as $entry) {
            $rows[] = $entry[2];
        }

        return array_reverse($rows);
    }

    /** @return Generator<int, LogRow> */
    private function parseSnapshot(string $path, string $file, int &$remainingBytes, int $maxFileBytes): Generator
    {
        $source = @fopen($path, 'rb');
        if ($source === false) {
            return;
        }

        try {
            $size = fstat($source)['size'] ?? 0;
            $length = min($size, $remainingBytes, $maxFileBytes);
            $offset = $size - $length;
            if ($length <= 0 || fseek($source, $offset) !== 0) {
                return;
            }

            $tail = stream_get_contents($source, $length);
        } finally {
            fclose($source);
        }

        if ($tail === false) {
            throw new RuntimeException('Unable to read the log snapshot.');
        }
        $remainingBytes -= strlen($tail);

        // When seeking into a file, require a line break before the first header.
        $header = '(?m)^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] \w+\.\w+: ';
        $start = preg_match('/'.$header.'/', $tail, $matches, PREG_OFFSET_CAPTURE, $offset > 0 ? 1 : 0);
        if ($start !== 1) {
            return;
        }

        $end = strlen($tail);
        if (! str_ends_with($tail, "\n")) {
            // Skip the in-progress entry, including any complete lines of its stack trace.
            preg_match_all('/'.$header.'/', $tail, $headers, PREG_OFFSET_CAPTURE, $matches[0][1]);
            $end = end($headers[0])[1];
        }

        if ($end <= $matches[0][1]) {
            return;
        }

        $snapshot = tmpfile();
        if ($snapshot === false) {
            throw new RuntimeException('Unable to create a temporary log snapshot.');
        }

        try {
            $contents = substr($tail, $matches[0][1], $end - $matches[0][1]);
            if (fwrite($snapshot, $contents) !== strlen($contents) || ! fflush($snapshot)) {
                throw new RuntimeException('Unable to write the log snapshot.');
            }

            yield from $this->parser->parse(stream_get_meta_data($snapshot)['uri'], $file);
        } finally {
            fclose($snapshot);
        }
    }
}
