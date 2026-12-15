<?php

namespace App\Console\Commands;

use App\Services\CombinedReceiptReconciliationService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

class ImportCombinedReceipts extends Command
{
    protected $signature = 'combined-orders:import-receipts {file : 已核实的平台账户收款账单，本机 UTF-8 CSV 文件}';

    protected $description = '导入平台收款流水并逐笔核对组合订单尾款，匹配后按美元净额入账';

    private const HEADER = ['merchant_id', 'reference', 'currency', 'amount', 'net_usd'];

    public function handle(CombinedReceiptReconciliationService $service): int
    {
        $path = realpath((string) $this->argument('file'));
        if (! $path || ! is_file($path) || ! is_readable($path) || ! ($stream = fopen($path, 'rb'))) {
            $this->error('无法打开本机账单文件。');

            return self::FAILURE;
        }

        $counts = ['credited' => 0, 'pending' => 0, 'duplicate' => 0, 'failed' => 0];
        $line = 1;
        try {
            $header = fgetcsv($stream, escape: '');
            if ($header) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            }
            if ($header !== self::HEADER) {
                $this->error('CSV 表头应为 '.implode(',', self::HEADER));

                return self::FAILURE;
            }

            while (($fields = fgetcsv($stream, escape: '')) !== false) {
                $line++;
                if ($fields === [null]) {
                    continue;
                }
                try {
                    $counts[$service->importRow($fields)]++;
                } catch (DomainException|UniqueConstraintViolationException $error) {
                    $counts['failed']++;
                    $message = $error instanceof DomainException ? $error->getMessage() : '流水号或关联凭证重复。';
                    $this->error("第 {$line} 条记录出错，{$message}");
                }
            }
            if (! feof($stream) || array_sum($counts) === 0) {
                $this->error('未读取到数据或文件未读完。');

                return self::FAILURE;
            }
        } catch (Throwable $error) {
            $this->error("第 {$line} 条记录处理异常，已中止导入。".get_class($error));

            return self::FAILURE;
        } finally {
            fclose($stream);
        }

        $this->info("入账 {$counts['credited']} 笔，待匹配 {$counts['pending']} 笔，已入账跳过 {$counts['duplicate']} 笔，失败 {$counts['failed']} 笔。");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
