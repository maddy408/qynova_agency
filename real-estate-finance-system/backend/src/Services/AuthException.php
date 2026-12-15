<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Domain-level auth failure. $statusCode is the HTTP status the controller
 * layer should map this to (401/403/409/422) - kept here so controllers
 * don't need a parallel switch statement on error type.
 */
final class AuthException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode = 400, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
