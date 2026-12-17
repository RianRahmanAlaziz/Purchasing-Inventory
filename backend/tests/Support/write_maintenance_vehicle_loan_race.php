<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\AccessMaintenanceWorkOrderEvidence;
use App\Domain\Maintenance\Actions\CancelMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Actions\ExecuteMaintenanceWorkOrder;
use App\Domain\Maintenance\Actions\VerifyMaintenanceWorkOrder;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Models\User;
use App\Domain\Inventory\Services\StockService;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Distribution\Actions\RecordDistribution;
use App\Domain\Distribution\Exceptions\DistributionConflict;
use App\Domain\Maintenance\Actions\ManageMaintenanceAssetDisposal;
use App\Domain\Transfer\Actions\TransferWorkflow;
use App\Domain\Transfer\Models\InventoryTransfer;
use App\Domain\Maintenance\Actions\RecordMaintenanceAtkCount;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test'
    || DB::transactionLevel() !== 0) {
    throw new RuntimeException('Work Order race worker restricted to purchasing_test.');
}
[$script, $actorId, $root, $barrier, $index, $clock] = $argv;
if (is_link($root) || realpath($root) === false
    || dirname(realpath($root)) !== realpath(sys_get_temp_dir())
    || preg_match('/\Amga-loan-race-[0-9a-f-]{36}\z/', basename($root)) !== 1
    || dirname($barrier) !== $root || preg_match('/\Abarrier-[0-9a-f-]{36}\z/', basename($barrier)) !== 1
    || ! in_array($index, ['0', '1'], true)) {
    throw new RuntimeException('Invalid isolated Work Order race directory.');
}
config(['filesystems.disks.maintenance_private.root' => $root]);
Storage::forgetDisk(MaintenanceDocumentFile::DISK);
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (($payload['asset_guard_enabled'] ?? false) === true) {
    config(['asset_integration.conflict_guard_enabled' => true]);
}
Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
$actor = User::query()->findOrFail((int) $actorId);
$temp = null;
try {
    if ($payload['operation'] === 'evidence') {
        $temp = tempnam($root, 'upload-');
        $bytes = base64_decode($payload['bytes'], true);
        if ($temp === false || $bytes === false || file_put_contents($temp, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Unable to prepare synthetic upload.');
        }
    }
    if (file_put_contents($barrier.'.ready.'.$index, 'ready') === false) {
        throw new RuntimeException('Unable to create ready signal.');
    }
    $deadline = hrtime(true) + 75_000_000_000;
    while (true) {
        clearstatcache(true, $barrier.'.go');
        if (is_file($barrier.'.go')) {
            break;
        }
        if (hrtime(true) > $deadline) {
            throw new RuntimeException('Work Order race start barrier timed out.');
        }
        usleep(10000);
    }
    $id = (string) $payload['id'];
    $data = $payload['data'];
    if ($payload['operation'] === 'transfer_send') {
        if (! config('asset_integration.conflict_guard_enabled', false)) {
            throw new RuntimeException('Asset transfer race requires enabled conflict guard.');
        }
        $transfer = app(TransferWorkflow::class)->send(
            InventoryTransfer::query()->findOrFail((int) $id), $actor,
        );
        echo json_encode(['status' => 201, 'id' => (int) $transfer->id], JSON_THROW_ON_ERROR);

        return;
    }
    if (in_array($payload['operation'], ['distribution_create', 'disposal_approve'], true)) {
        if (! config('asset_integration.conflict_guard_enabled', false)) {
            throw new RuntimeException('Disposal race requires enabled conflict guard.');
        }
        if ($payload['operation'] === 'distribution_create') {
            $row = app(RecordDistribution::class)->execute($data, $actor);
        } else {
            $row = app(ManageMaintenanceAssetDisposal::class)->transition((int) $id, 'approve', $data, $actor)['event'];
        }
        echo json_encode(['status' => 201, 'id' => (int) $row->id], JSON_THROW_ON_ERROR);

        return;
    }
    $result = match ($payload['operation']) {
        'approve', 'reject', 'cancel' => app(\App\Domain\Maintenance\Actions\DecideMaintenanceVehicleLoan::class)->execute((int) $id, $payload['operation'], $data['expected_sequence_no'], $data['reason'], $data['idempotency_key'], $actor),
        'handover', 'return' => app(\App\Domain\Maintenance\Actions\ExecuteMaintenanceVehicleLoanCustody::class)->execute((int) $id, $payload['operation'], $data['expected_sequence_no'], $data['reason'], $data['idempotency_key'], $actor, $data['odometer_km'], $data['condition_note']),
        default => throw new RuntimeException('Unknown loan race operation.'),
    };
    $row = $result['issue'] ?? $result['work_order'] ?? $result['event'] ?? $result['row'];
    // Internal worker convention: 201 means newly recorded, 200 replay.
    // This is not an HTTP endpoint contract.
    echo json_encode(['status' => $result['replayed'] ? 200 : 201, 'id' => (int) $row->id], JSON_THROW_ON_ERROR);
} catch (MaintenanceRequestConflict|StockConflictException|DistributionConflict $exception) {
    echo json_encode(['status' => 409, 'conflict' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (MaintenanceDocumentFileException $exception) {
    echo json_encode(['status' => $exception->httpStatus, 'reason_code' => $exception->reasonCode], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
} catch (AuthorizationException $exception) {
    echo json_encode(['status' => 403], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode(['status' => $exception->getStatusCode()], JSON_THROW_ON_ERROR);
} finally {
    if (is_string($temp) && is_file($temp)) {
        unlink($temp);
    }
}
