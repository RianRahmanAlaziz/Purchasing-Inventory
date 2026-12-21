<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\SaveMaintenanceMeterReading;
use App\Domain\Maintenance\Actions\SaveMaintenanceVehicleProfile;
use App\Domain\Maintenance\Actions\VehicleProfileConflict;
use App\Domain\Maintenance\Exceptions\MeterReadingConflict;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test') {
    throw new RuntimeException('Meter race worker is restricted to purchasing_test.');
}

[$script, $actorId, $profileId, $barrier, $index] = $argv;
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$actor = User::query()->findOrFail((int) $actorId);
if (file_put_contents($barrier.'.ready.'.$index, 'ready') === false) {
    throw new RuntimeException('Unable to create ready signal.');
}

// Allow the parent its full bounded startup window before timing out.
$deadline = hrtime(true) + 75_000_000_000;
while (! is_file($barrier.'.go')) {
    if (hrtime(true) > $deadline) {
        throw new RuntimeException('Meter start barrier timed out.');
    }
    usleep(10000);
    clearstatcache();
}

try {
    $action = app(SaveMaintenanceMeterReading::class);
    $result = match ($payload['operation']) {
        'record' => $action->record((int) $profileId, $payload['data'], $actor),
        'correct' => $action->correct((int) $profileId, (int) $payload['reading_id'], $payload['data'], $actor),
        'mode' => app(SaveMaintenanceVehicleProfile::class)->update((int) $profileId, $payload['data'], $actor),
        default => throw new RuntimeException('Unknown meter test operation.'),
    };
    echo json_encode([
        'status' => $payload['operation'] === 'record' ? 201 : 200,
        'id' => $result->id,
    ], JSON_THROW_ON_ERROR);
} catch (MeterReadingConflict | VehicleProfileConflict $exception) {
    echo json_encode(['status' => 409, 'conflict' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
}
