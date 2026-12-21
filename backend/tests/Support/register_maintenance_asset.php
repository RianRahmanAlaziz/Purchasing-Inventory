<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\RegisterAssetsFromConfirmedGrn;
use App\Domain\Maintenance\Exceptions\AssetRegistrationConflict;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test') {
    throw new RuntimeException('Concurrent registration worker is restricted to purchasing_test.');
}

[$script, $actorId, $barrier, $index] = $argv;
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$actor = User::query()->findOrFail((int) $actorId);
if (file_put_contents($barrier.'.ready.'.$index, 'ready') === false) {
    throw new RuntimeException('Unable to create ready signal.');
}

$deadline = microtime(true) + 25;
while (! is_file($barrier.'.go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Registration start barrier timed out.');
    }
    usleep(10000);
    clearstatcache();
}

try {
    $result = app(RegisterAssetsFromConfirmedGrn::class)->execute($payload, $actor);
    echo json_encode([
        'status' => $result['replayed'] ? 200 : 201,
        'registration_id' => $result['data']['registration_id'],
        'asset_ids' => array_column($result['data']['assets'], 'id'),
    ], JSON_THROW_ON_ERROR);
} catch (AssetRegistrationConflict $exception) {
    echo json_encode(['status' => 409, 'conflict' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
