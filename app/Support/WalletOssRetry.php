<?php

namespace App\Support;

use Closure;
use OSS\Core\OssException;
use Throwable;

final class WalletOssRetry
{
    /**
     * The OSS SDK wraps cURL errors without an exception code. Flysystem may wrap those again.
     * Only retry transport timeouts. Access denials, conflicts and verification failures must propagate.
     *
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    public static function run(Closure $operation): mixed
    {
        return retry(3, $operation, 250, static function (Throwable $exception): bool {
            do {
                if ($exception instanceof OssException) {
                    return str_starts_with($exception->getMessage(), 'RequestCoreException: cURL error:')
                        && str_ends_with($exception->getMessage(), ' (28)');
                }
            } while ($exception = $exception->getPrevious());

            return false;
        });
    }
}
