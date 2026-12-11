<?php

namespace App\Support;

use App\Models\CryptoCheckout;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use Throwable;

final class CryptoCheckoutFailure extends DomainException
{
    public readonly bool $exhausted;

    public function __construct(public readonly int $preparationFailures, Throwable $previous)
    {
        $this->exhausted = $preparationFailures > CryptoCheckout::MAX_PREPARATION_RETRIES;
        parent::__construct($this->exhausted ? 'Crypto checkout preparation retries exhausted.' : 'Crypto checkout preparation will retry.', previous: $previous);
    }

    /**
     * @return array{step: string, cause: string, exception: string, source: string, provider_http_status?: int}
     */
    public static function diagnostics(Throwable $error): array
    {
        while ($error->getPrevious() !== null) {
            $error = $error->getPrevious();
        }

        $steps = [];
        foreach ($error->getTrace() as $frame) {
            $class = $frame['class'] ?? '';
            if (Str::startsWith($class, ['App\\Services\\', 'App\\Support\\']) && ! str_contains($frame['function'], '{')) {
                $steps[] = class_basename($class).'::'.$frame['function'];
            }
        }

        $details = [
            'step' => $steps ? implode(' → ', array_reverse($steps)) : 'PrepareCryptoCheckouts::handle',
            'cause' => self::safeCause($error),
            'exception' => class_basename($error),
            'source' => basename($error->getFile()).':'.$error->getLine(),
        ];
        if ($error instanceof DomainException && $error->getCode() >= 400 && $error->getCode() <= 599) {
            $details['provider_http_status'] = $error->getCode();
        }

        return $details;
    }

    private static function safeCause(Throwable $error): string
    {
        // The crypto domain and Tatum clients use local reason strings. Transport and SQL exceptions can contain credentials.
        if (in_array($error::class, [DomainException::class, InvalidArgumentException::class, LogicException::class], true)
            && Str::is([app_path('Services/Crypto*.php'), app_path('Services/Tatum*Client.php'),
                app_path('Support/Crypto*.php'), app_path('Models/Crypto*.php')], $error->getFile())
            && $error->getMessage() !== '') {
            return $error->getMessage();
        }

        if ($error instanceof PDOException && preg_match('/^[A-Z0-9]{5}$/D', (string) $error->getCode())) {
            return 'Database operation failed (SQLSTATE '.$error->getCode().').';
        }

        return match (true) {
            $error instanceof PDOException => 'Database operation failed.',
            $error instanceof ModelNotFoundException => 'Required record missing: '.class_basename($error->getModel()).'.',
            $error instanceof ValidationException => 'Payment configuration failed validation.',
            $error instanceof LockTimeoutException => 'Timed out waiting for a lock.',
            default => 'Unexpected '.class_basename($error).'.',
        };
    }
}
