<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\ConfigureMaintenanceCompanyScope;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test') {
    throw new RuntimeException('Scope race restricted to isolated purchasing_test.');
}
[$script, $actorId, $targetId, $root, $index] = $argv;
if (! in_array($index, ['0', '1'], true) || is_link($root) || realpath($root) === false
    || dirname(realpath($root)) !== realpath(sys_get_temp_dir())
    || ! preg_match('/\Amga-scope-race-[0-9a-f-]{36}\z/', basename($root))) {
    throw new RuntimeException('Invalid race directory.');
}
$actor = User::query()->whereKey((int) $actorId)->where('name', 'like', 'Scope race %')->firstOrFail();
$target = User::query()->whereKey((int) $targetId)->where('name', 'like', 'Scope race %')->firstOrFail();
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($root.'/ready.'.$index, 'ready');
$deadline = hrtime(true) + 60_000_000_000;
while (! is_file($root.'/go')) {
    clearstatcache(true, $root.'/go');
    if (hrtime(true) > $deadline) {
        throw new RuntimeException('Scope barrier timed out.');
    }
    usleep(10000);
}
try {
    $result = app(ConfigureMaintenanceCompanyScope::class)->execute($actor, (int) $target->id, $input);
    echo json_encode(['status' => 200, 'replayed' => $result['replayed'], 'event_id' => $result['event']->id], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode(['status' => $exception->getStatusCode()], JSON_THROW_ON_ERROR);
}
