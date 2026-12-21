<?php

declare(strict_types=1);

use App\Domain\Maintenance\Actions\CollectPreventiveReminderIntents;
use App\Domain\Maintenance\Actions\DeliverPreventiveReminder;
use App\Domain\Maintenance\Actions\QueuePreventiveReminder;
use App\Domain\Maintenance\Jobs\DeliverPreventiveReminderJob;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'purchasing_test'
    || DB::transactionLevel() !== 0) {
    throw new RuntimeException('Reminder race worker restricted to purchasing_test.');
}
[$script, $profileId, $root, $barrier, $index, $clock] = $argv;
if (is_link($root) || realpath($root) === false
    || dirname(realpath($root)) !== realpath(sys_get_temp_dir())
    || preg_match('/\Amga-reminder-race-[0-9a-f-]{36}\z/', basename($root)) !== 1
    || dirname($barrier) !== $root || preg_match('/\Abarrier-[0-9a-f-]{36}\z/', basename($barrier)) !== 1
    || ! in_array($index, ['0', '1'], true)) {
    throw new RuntimeException('Invalid isolated reminder race directory.');
}
$profile = DB::table('maintenance_vehicle_profiles as p')->join('maintenance_assets as a', 'a.id', '=', 'p.asset_id')
    ->where('p.id', (int) $profileId)->where('a.asset_code', 'like', 'REM-RACE-%')->first(['p.id']);
if ($profile === null) {
    throw new RuntimeException('Synthetic reminder fixture not found.');
}
$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$id = (int) $payload['id'];
if ($payload['operation'] === 'collect' ? $id !== (int) $profileId
    : ! DB::table('maintenance_reminder_deliveries')->where('id', $id)->where('vehicle_profile_id', $profileId)->exists()) {
    throw new RuntimeException('Race target outside synthetic profile.');
}
Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
CarbonImmutable::setTestNow(CarbonImmutable::parse($clock, 'UTC'));
config(['maintenance.preventive_reminders.delivery_enabled' => true,
    'maintenance.preventive_reminders.automation_enabled' => true,
    'maintenance.preventive_reminders.orphan_recovery_enabled' => true,
    'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => DB::getDefaultConnection(),
    'queue.failed.table' => 'failed_jobs']);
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
        throw new RuntimeException('Reminder race start barrier timed out.');
    }
    usleep(10000);
}
$action = app(DeliverPreventiveReminder::class);
$result = match ($payload['operation']) {
    'collect' => app(CollectPreventiveReminderIntents::class)->collect($id),
    'queue' => ['status' => app(QueuePreventiveReminder::class)->request($id)],
    'recover' => ['status' => app(QueuePreventiveReminder::class)->recover($id)],
    'deliver' => $action->deliverWithRetry($id),
    'fail_write' => (function () use ($action, $id): array {
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event): void {
            if ($event->event === 'sent') {
                throw new RuntimeException('Synthetic race write failure.');
            }
        });

        return $action->deliverWithRetry($id);
    })(),
    'handle' => (function () use ($action, $id): array {
        (new DeliverPreventiveReminderJob($id))->handle($action);

        return ['status' => 'handled'];
    })(),
    'reserve_exit', 'commit_exit' => (function () use ($action, $id, $payload): array {
        // Only pop the dedicated test queue if it contains exactly this fixture.
        $row = DB::table('jobs')->where('queue', DeliverPreventiveReminderJob::QUEUE)->sole();
        $jobPayload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        if ($jobPayload['displayName'] !== DeliverPreventiveReminderJob::class.':'.$id) {
            throw new RuntimeException('Unexpected queue fixture.');
        }
        $job = Queue::connection(DeliverPreventiveReminderJob::CONNECTION)->pop(DeliverPreventiveReminderJob::QUEUE);
        if ($job === null || $job->getJobId() != $row->id) {
            throw new RuntimeException('Expected reserved fixture job.');
        }
        // Deliberately exit without fire/delete/release; simulate interruption
        // before execution or after the domain commit but before acknowledgement.
        return $payload['operation'] === 'reserve_exit' ? ['status' => 'reserved'] : $action->deliverWithRetry($id);
    })(),
    default => throw new RuntimeException('Unknown reminder race operation.'),
};
echo json_encode($result, JSON_THROW_ON_ERROR);
