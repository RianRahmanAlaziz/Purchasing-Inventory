<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\PublishOperationalCalendar;
use App\Domain\Maintenance\Actions\PublishNationalHolidaySet;
use App\Domain\Maintenance\Actions\SaveVehicleOperationalHistory;
use App\Domain\Maintenance\Actions\SaveVehicleExemption;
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
    throw new RuntimeException('Operational race worker restricted to purchasing_test.');
}

[$script, $actorId, $profileId, $barrier, $index] = $argv;
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
// Match the parent's fixed test date, including when the suite is rerun later.
Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'));
$actor = User::query()->findOrFail((int) $actorId);
if (file_put_contents($barrier.'.ready.'.$index, 'ready') === false) {
    throw new RuntimeException('Unable to create ready signal.');
}
$deadline = microtime(true) + 25;
while (! is_file($barrier.'.go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Operational start barrier timed out.');
    }
    usleep(10000);
    clearstatcache();
}

try {
    $result = match ($payload['operation']) {
        'calendar_create' => app(PublishOperationalCalendar::class)->create($payload['data'], $actor),
        'calendar_publish' => app(PublishOperationalCalendar::class)->publish((int) $payload['calendar_id'], $payload['data'], $actor),
        'holiday_publish' => app(PublishNationalHolidaySet::class)->execute($payload['data'], $actor),
        'pic_assign' => app(SaveVehicleOperationalHistory::class)->assign((int) $profileId, $payload['data'], $actor),
        'exemption_approve' => app(SaveVehicleExemption::class)->decide((int) $payload['exemption_id'], true, $payload['data'], $actor),
        default => throw new RuntimeException('Unknown operational test operation.'),
    };
    echo json_encode(['status' => $payload['operation'] === 'exemption_approve' ? 200 : 201, 'id' => $result->id], JSON_THROW_ON_ERROR);
} catch (OperationalCalendarConflict $exception) {
    echo json_encode(['status' => 409, 'conflict' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
}
