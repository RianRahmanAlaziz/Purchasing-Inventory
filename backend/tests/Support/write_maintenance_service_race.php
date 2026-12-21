<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\DecideServiceEvidence;
use App\Domain\Maintenance\Actions\SubmitServiceEvidence;
use App\Domain\Maintenance\Actions\PublishMaintenancePlan;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test') {
    throw new RuntimeException('Service race worker restricted to purchasing_test.');
}

[$script, $actorId, $planId, $barrier, $index, $clock] = $argv;
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
$actor = User::query()->findOrFail((int) $actorId);
if (file_put_contents($barrier.'.ready.'.$index, 'ready') === false) {
    throw new RuntimeException('Unable to create ready signal.');
}
$deadline = microtime(true) + 25;
while (! is_file($barrier.'.go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Service race start barrier timed out.');
    }
    usleep(10000);
    clearstatcache();
}

try {
    $result = match ($payload['operation']) {
        'submit' => app(SubmitServiceEvidence::class)->submit((int) $planId, $payload['data'], $actor),
        'approve', 'reject' => app(DecideServiceEvidence::class)->decide(
            (int) $payload['submission_id'], $payload['operation'] === 'approve', $payload['data'], $actor
        ),
        'publish' => ['row' => app(PublishMaintenancePlan::class)->publish((int) $planId, $payload['data'], $actor), 'replayed' => false],
        default => throw new RuntimeException('Unknown service race operation.'),
    };
    echo json_encode(['status' => $result['replayed'] ? 200 : 201, 'id' => (int) $result['row']->id], JSON_THROW_ON_ERROR);
} catch (ServiceEvidenceConflict $exception) {
    echo json_encode(['status' => 409, 'conflict' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
} catch (AuthorizationException $exception) {
    echo json_encode(['status' => 403], JSON_THROW_ON_ERROR);
}
