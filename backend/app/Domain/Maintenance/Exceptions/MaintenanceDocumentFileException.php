<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Exceptions;

use RuntimeException;

final class MaintenanceDocumentFileException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        public readonly int $httpStatus,
        string $message,
    ) {
        parent::__construct($message);
    }
}
