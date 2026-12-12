<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\RecordOperationalReminder;
use App\Domain\Maintenance\Actions\SaveMaintenanceMeterReading;
use App\Domain\Maintenance\Exceptions\MeterReadingConflict;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test') {
    throw new RuntimeException('Reminder race worker restricted to purchasing_test.');
}

[$script, $actorId, $profileId, $barrier, $index, $clock] = $argv;
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
// Match the parent's fixed test date, including when the suite is rerun later.
Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
$actor = User::query()->findOrFail((int) $actorId);
if (file_put_contents($barrier.'.ready.'.$index, 'ready') === false) {
    throw new RuntimeException('Unable to create ready signal.');
}
$deadline = microtime(true) + 25;
while (! is_file($barrier.'.go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Reminder start barrier timed out.');
    }
    usleep(10000);
    clearstatcache();
}

try {
    if ($payload['operation'] === 'reminder') {
        $result = app(RecordOperationalReminder::class)->record(
            MaintenanceVehicleProfile::query()->findOrFail((int) $profileId), $payload['data'], $actor
        );
        $response = ['status' => $result['replayed'] ? 200 : 201, 'id' => (int) $result['row']->id];
    } elseif ($payload['operation'] === 'meter') {
        $row = app(SaveMaintenanceMeterReading::class)->record((int) $profileId, $payload['data'], $actor);
        $response = ['status' => 201, 'id' => (int) $row->id];
    } else {
        throw new RuntimeException('Unknown reminder race operation.');
    }
    echo json_encode($response, JSON_THROW_ON_ERROR);
} catch (OperationalCalendarConflict | MeterReadingConflict $exception) {
    echo json_encode(['status' => 409, 'conflict' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
}
