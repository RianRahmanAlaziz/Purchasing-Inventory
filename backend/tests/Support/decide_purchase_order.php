<?php

declare(strict_types=1);

use App\Domain\Purchasing\Actions\PurchaseOrderWorkflow;
use App\Domain\Purchasing\Exceptions\PurchaseOrderConflict;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

if (
    ! $app->environment('testing')
    || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name
    !== 'purchasing_test'
) {
    throw new RuntimeException(
        'Concurrency worker hanya boleh berjalan di purchasing_test.'
    );
}

[, $poId, $actorId, $barrier, $workerId] = $argv;

Queue::fake([
    SendQueuedNotifications::class,
]);

$po = PurchaseOrder::query()->findOrFail((int) $poId);

$actor = User::query()->findOrFail((int) $actorId);

// Memberitahu proses induk bahwa worker siap.
file_put_contents(
    $barrier.'/ready-'.$workerId,
    'ready'
);

$deadline = microtime(true) + 20;

while (! is_file($barrier.'/go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Worker barrier timeout.');
    }

    usleep(10000);

    clearstatcache();
}

try {
    $result = app(PurchaseOrderWorkflow::class)
        ->approve($po, $actor, 'hr');

    echo json_encode([
        'success' => true,
        'status' => $result->status,
        'actor_id' => (int) $actor->id,
    ], JSON_THROW_ON_ERROR);
} catch (PurchaseOrderConflict $exception) {
    echo json_encode([
        'success' => false,
        'conflict' => true,
        'actor_id' => (int) $actor->id,
    ], JSON_THROW_ON_ERROR);
}
