<?php

declare(strict_types=1);

namespace App\Services;

final class LicenseClientException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode = 400, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
