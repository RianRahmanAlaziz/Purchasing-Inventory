<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Exceptions;

use RuntimeException;

final class MaintenanceRequestConflict extends RuntimeException
{
}
