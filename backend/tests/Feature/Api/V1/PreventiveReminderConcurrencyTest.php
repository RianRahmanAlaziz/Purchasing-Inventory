<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Console\Commands\RunPreventiveReminders;
use Illuminate\Support\Facades\Cache;
use Illuminate\Console\Scheduling\Schedule;
use App\Domain\Maintenance\Actions\CollectPreventiveReminderIntents;
use App\Domain\Maintenance\Actions\DeliverPreventiveReminder;
use App\Domain\Maintenance\Actions\QueuePreventiveReminder;
use App\Domain\Maintenance\Jobs\DeliverPreventiveReminderJob;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Log;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Notifications\PreventiveReminderNotification;
use App\Domain\Purchasing\Notifications\PurchaseOrderNotification;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderGaRecipient;
use App\Domain\Maintenance\Models\MaintenanceReminderSignal;
use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use App\Domain\Maintenance\Models\MaintenanceReminderEvent;
use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentRuleDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentVersion;
use App\Domain\Maintenance\Models\MaintenanceDocumentDecision;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheck;
use App\Domain\Maintenance\Models\MaintenanceDocumentCheckDecision;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Permission;

final class PreventiveReminderConcurrencyTest extends TestCase
{
    private array $fixture = [];
    private ?string $raceRoot = null;
    private array $inventoryBefore = [];
    private array $rolesBefore = [];
    private array $permissionsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, $this->queueRows()->count(), 'Dedicated testing queue must be empty; do not clear unrelated jobs.');
        $this->raceRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mga-reminder-race-'.Str::uuid();
        $this->assertTrue(mkdir($this->raceRoot, 0700));
        $this->inventoryBefore = $this->inventoryCounts();
        $this->rolesBefore = Role::query()->orderBy('id')->pluck('id')->all();
        $this->permissionsBefore = Permission::query()->orderBy('id')->pluck('id')->all();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['maintenance.preventive_reminders.delivery_enabled' => true,
            'maintenance.preventive_reminders.automation_enabled' => true,
            'maintenance.preventive_reminders.orphan_recovery_enabled' => true,
            'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => DB::getDefaultConnection(),
            'queue.failed.table' => 'failed_jobs']);
        $this->fixture = DB::transaction(fn () => $this->buildFixture());
    }

    private function profile(): MaintenanceVehicleProfile
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Document '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'REM-RACE-'.Str::upper(Str::random(16));
        $asset->asset_name = 'Unit Uji Plan';
        $asset->asset_type = 'vehicle';
        $asset->registration_source = 'legacy_manual';
        $asset->registered_by = $actor->id;
        $asset->registered_at = '2026-12-11 01:00:00';
        $asset->created_at = '2026-12-11 01:00:00';
        $asset->is_active = true;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = 'odometer_km';
        $profile->created_by = $actor->id;
        $profile->created_at = '2026-12-11 01:00:00';
        $profile->save();

        return $profile;
    }

    private function row(string $class, array $attributes): mixed
    {
        $row = new $class();
        $row->forceFill($attributes)->save();
        return $row->refresh();
    }

    private function requirement(?MaintenanceVehicleProfile $profile = null, string $type = 'kir'): MaintenanceDocumentRequirement
    {
        $profile ??= $this->profile();
        return $this->row(MaintenanceDocumentRequirement::class, [
            'vehicle_profile_id' => $profile->id, 'document_type' => $type,
            'created_by' => $profile->created_by, 'created_at' => '2026-12-11 01:00:00',
        ]);
    }

    private function rule(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceDocumentRuleVersion
    {
        return $this->row(MaintenanceDocumentRuleVersion::class, array_replace([
            'requirement_id' => $req->id, 'effective_from' => '2027-01-01', 'applicability' => 'required',
            'check_interval_months' => MaintenanceDocumentRequirement::DEFAULT_CHECK_MONTHS[$req->document_type],
            'check_warning_days' => 14, 'expiry_warning_days' => 30, 'reason' => 'Synthetic rule proposal.',
            'proposed_by' => $req->created_by, 'created_at' => '2026-12-11 01:00:00',
        ], $changes));
    }

    private function ruleDecision(MaintenanceDocumentRuleVersion $rule, array $changes = []): MaintenanceDocumentRuleDecision
    {
        return $this->row(MaintenanceDocumentRuleDecision::class, array_replace([
            'requirement_id' => $rule->requirement_id, 'rule_version_id' => $rule->id,
            'proposed_by' => $rule->proposed_by, 'effective_from' => $rule->effective_from->toDateString(),
            'decision' => 'approved', 'approved_slot' => 1,
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic independent rule decision.',
        ], $changes));
    }

    private function document(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceDocumentVersion
    {
        return $this->row(MaintenanceDocumentVersion::class, array_replace([
            'requirement_id' => $req->id, 'change_kind' => 'initial',
            'owner_company_id' => $req->vehicleProfile->asset->company_id,
            'document_holder_name' => 'Synthetic holder', 'document_number' => 'TEST-001',
            'issued_on' => '2026-12-01', 'valid_from' => '2026-12-01', 'expires_on' => '2027-06-01',
            'evidence_reference' => 'Synthetic reference, not uploaded evidence.',
            'notes' => 'Synthetic document candidate.', 'submitted_by' => $req->created_by,
            'created_at' => '2026-12-11 01:00:00',
        ], $changes));
    }

    private function decision(MaintenanceDocumentVersion $doc, array $changes = []): MaintenanceDocumentDecision
    {
        return $this->row(MaintenanceDocumentDecision::class, array_replace([
            'requirement_id' => $doc->requirement_id, 'document_version_id' => $doc->id,
            'submitted_by' => $doc->submitted_by, 'decision' => 'approved',
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic document decision.',
        ], $changes));
    }

    private function config(MaintenanceVehicleProfile $profile, array $changes = []): MaintenanceReminderConfigVersion
    {
        return $this->row(MaintenanceReminderConfigVersion::class, array_replace([
            'company_id' => $profile->asset->company_id, 'effective_from' => '2027-01-01',
            'published_by' => $profile->created_by, 'published_at' => '2026-12-11 03:00:00',
            'reason' => 'Synthetic reminder configuration.',
        ], $changes));
    }

    private function ga(MaintenanceReminderConfigVersion $config, ?int $user = null): MaintenanceReminderGaRecipient
    {
        return $this->row(MaintenanceReminderGaRecipient::class, [
            'config_version_id' => $config->id, 'user_id' => $user ?? $config->published_by,
        ]);
    }

    private function recipient(bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        $user->assignRole(Role::findOrCreate('rem_scan_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        $user->givePermissionTo(['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies',
            'maintenance.meters.view', 'maintenance.plans.view', 'maintenance.documents.view',
            'maintenance.preventive-reminders.receive']);

        return $user;
    }

    private function history(MaintenanceReminderDelivery $delivery): array
    {
        return $delivery->events()->reorder('id')->get()->map(fn ($event) => [
            $event->event, $event->attempt_no, $event->terminal_slot, $event->outcome_slot,
        ])->all();
    }

    private function queueRows(): \Illuminate\Database\Query\Builder
    {
        return DB::table('jobs')->where('queue', DeliverPreventiveReminderJob::QUEUE);
    }

    private function pop(): \Illuminate\Contracts\Queue\Job
    {
        $job = Queue::connection(DeliverPreventiveReminderJob::CONNECTION)->pop(DeliverPreventiveReminderJob::QUEUE);
        $this->assertNotNull($job);

        return $job;
    }


    private function buildFixture(): array
    {
        $profile = $this->profile();
        $req = $this->requirement($profile);
        $rule = $this->rule($req);
        $ruleDecision = $this->ruleDecision($rule);
        $doc = $this->document($req, ['expires_on' => '2027-02-01']);
        $decision = $this->decision($doc);
        $ga = $this->recipient();
        $config = $this->config($profile, ['enabled' => true]);
        $this->ga($config, $ga->id);

        return ['profile' => $profile->id, 'asset' => $profile->asset_id,
            'company' => $profile->asset->company_id, 'requirement' => $req->id,
            'ga' => $ga->id, 'role' => $ga->roles()->sole()->id,
            'users' => [$profile->created_by, $ruleDecision->decided_by, $decision->decided_by, $ga->id]];
    }

    protected function tearDown(): void
    {
        try {
            if ($this->fixture !== []) {
                $f = $this->fixture;
                DB::transaction(function () use ($f): void {
                    $deliveries = DB::table('maintenance_reminder_deliveries')->where('vehicle_profile_id', $f['profile'])->pluck('id');
                    foreach ($deliveries as $id) {
                        $tag = DeliverPreventiveReminderJob::class.':'.$id;
                        foreach (['jobs', 'failed_jobs'] as $table) {
                            DB::table($table)->where('queue', DeliverPreventiveReminderJob::QUEUE)
                                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(payload) THEN payload ELSE '{}' END, '$.displayName')) = ?", [$tag])->delete();
                        }
                        DB::table('notifications')->where('id', PreventiveReminderNotification::id((int) $id))
                            ->where('notifiable_id', $f['ga'])->where('type', PreventiveReminderNotification::TYPE)->delete();
                    }
                    DB::table('maintenance_reminder_queue_recoveries')->whereIn('delivery_id', $deliveries)->delete();
                    $signals = DB::table('maintenance_reminder_signals')->where('vehicle_profile_id', $f['profile'])->pluck('id');
                    DB::table('maintenance_reminder_events')->whereIn('signal_id', $signals)->delete();
                    DB::table('maintenance_reminder_deliveries')->whereIn('id', $deliveries)->delete();
                    DB::table('maintenance_reminder_signals')->whereIn('id', $signals)->delete();
                    $configs = DB::table('maintenance_reminder_config_versions')->where('company_id', $f['company'])->pluck('id');
                    DB::table('maintenance_reminder_ga_recipients')->whereIn('config_version_id', $configs)->delete();
                    DB::table('maintenance_reminder_config_versions')->whereIn('id', $configs)->delete();
                    DB::table('maintenance_document_decisions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_versions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_rule_decisions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_rule_versions')->where('requirement_id', $f['requirement'])->delete();
                    DB::table('maintenance_document_requirements')->where('id', $f['requirement'])->delete();
                    DB::table('maintenance_vehicle_profiles')->where('id', $f['profile'])->delete();
                    DB::table('maintenance_assets')->where('id', $f['asset'])->delete();
                    DB::table('companies')->where('id', $f['company'])->delete();
                    foreach ($f['users'] as $id) {
                        $user = User::query()->findOrFail($id);
                        $user->syncRoles([]);
                        $user->syncPermissions([]);
                        $this->forgetMaintenanceScopeFixture((int) $id);
                        DB::table('users')->where('id', $id)->delete();
                    }
                    Role::query()->findOrFail($f['role'])->delete();
                });
                $this->assertSame($this->inventoryBefore, $this->inventoryCounts());
                $this->assertSame($this->rolesBefore, Role::query()->orderBy('id')->pluck('id')->all());
                $this->assertSame($this->permissionsBefore, Permission::query()->orderBy('id')->pluck('id')->all());
                $this->assertSame(0, $this->queueRows()->count());
            }
        } finally {
            if ($this->raceRoot !== null && is_dir($this->raceRoot)) {
                File::deleteDirectory($this->raceRoot);
            }
            $this->travelBack();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            parent::tearDown();
        }
    }

    private function inventoryCounts(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(),
            ['office_assets', 'asset_events', 'stock_movements', 'inventory_balances']);
    }

    private function race(array $payloads): array
    {
        $c = config('database.connections.mysql');
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'purchasing_test',
            'DB_URL' => '', 'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'],
            'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password'],
            'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array',
        ];
        $barrier = $this->raceRoot.DIRECTORY_SEPARATOR.'barrier-'.Str::uuid();
        $processes = [];
        try {
            foreach ($payloads as $index => $payload) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/write_maintenance_preventive_reminder_race.php'),
                    (string) $this->fixture['profile'],
                    $this->raceRoot, $barrier, (string) $index, CarbonImmutable::now('UTC')->toDateTimeString(),
                ], base_path(), $env, input: json_encode($payload, JSON_THROW_ON_ERROR), timeout: 120);
                $processes[] = $process;
                $process->start();
            }
            $deadline = hrtime(true) + 60_000_000_000;
            do {
                $ready = true;
                foreach ($processes as $index => $process) {
                    $signal = $barrier.'.ready.'.$index;
                    clearstatcache(true, $signal);
                    $present = is_file($signal);
                    $ready = $present && $ready;
                    if (! $process->isRunning()) {
                        $this->fail('Reminder worker exited early: '.$process->getErrorOutput().' '.$process->getOutput());
                    }
                }
                if ($ready) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            $this->assertTrue($ready, 'Reminder workers did not reach barrier: '.json_encode(
                array_map(fn (Process $p) => [$p->getStatus(), $p->getErrorOutput()], $processes), JSON_THROW_ON_ERROR));
            $this->assertNotFalse(file_put_contents($barrier.'.go', 'go'));

            return array_map(function (Process $process): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().' '.$process->getOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $index => $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
                $signal = $barrier.'.ready.'.$index;
                clearstatcache(true, $signal);
                if (is_file($signal)) {
                    unlink($signal);
                }
            }
            clearstatcache(true, $barrier.'.go');
            if (is_file($barrier.'.go')) {
                unlink($barrier.'.go');
            }
        }
    }


    private function payload(string $operation, ?MaintenanceReminderDelivery $delivery = null): array
    {
        return ['operation' => $operation, 'id' => $delivery?->id ?? $this->fixture['profile']];
    }

    private function paired(string $operation, ?MaintenanceReminderDelivery $delivery = null): array
    {
        $payload = $this->payload($operation, $delivery);

        return $this->race([$payload, $payload]);
    }

    private function statuses(array $results, array $expected): void
    {
        $actual = array_column($results, 'status');
        sort($actual);
        sort($expected);
        $this->assertSame($expected, $actual, json_encode($results, JSON_THROW_ON_ERROR));
    }

    private function pending(): MaintenanceReminderDelivery
    {
        $result = app(CollectPreventiveReminderIntents::class)->collect($this->fixture['profile']);
        $this->assertCount(1, $result['delivery_ids']);

        return MaintenanceReminderDelivery::query()->findOrFail($result['delivery_ids'][0]);
    }

    private function queued(): MaintenanceReminderDelivery
    {
        $delivery = $this->pending();
        $this->assertSame('queued', app(QueuePreventiveReminder::class)->request($delivery->id));

        return $delivery;
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    }

    private function assertSent(MaintenanceReminderDelivery $delivery, int $attempt = 1): void
    {
        $event = $delivery->events()->where('terminal_slot', 1)->sole();
        $this->assertSame('sent', $event->event);
        $this->assertSame($attempt, $event->attempt_no);
        $id = PreventiveReminderNotification::id($delivery->id);
        $this->assertSame($id, $event->notification_id);
        $row = DB::table('notifications')->where('id', $id)->sole();
        $this->assertSame($this->fixture['ga'], (int) $row->notifiable_id);
        $this->assertSame(PreventiveReminderNotification::TYPE, $row->type);
        $this->assertSame(1, $delivery->events()->where('event', 'sent')->count());
    }

    public function test_concurrent_collection_creates_one_signal_and_intent(): void
    {
        $results = $this->paired('collect');
        $this->statuses($results, ['collected', 'collected']);
        $this->assertSame($results[0]['signal_ids'], $results[1]['signal_ids']);
        $this->assertCount(1, array_merge($results[0]['delivery_ids'], $results[1]['delivery_ids']));
        $this->assertSame(1, MaintenanceReminderSignal::query()->where('vehicle_profile_id', $this->fixture['profile'])->count());
        $this->assertSame(1, MaintenanceReminderDelivery::query()->where('vehicle_profile_id', $this->fixture['profile'])->count());
    }

    public function test_concurrent_initial_handoff_creates_one_job_and_queued_event(): void
    {
        $delivery = $this->pending();
        $this->statuses($this->paired('queue', $delivery), ['queued', 'already_queued']);
        $this->assertSame(1, $this->queueRows()->count());
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
    }

    public function test_duplicate_job_handlers_across_processes_create_one_notification(): void
    {
        $delivery = $this->queued();
        $this->statuses($this->paired('handle', $delivery), ['handled', 'handled']);
        $this->assertSent($delivery);
        $this->assertSame([['queued', 0, null, null], ['attempt_started', 1, null, null], ['sent', 1, 1, 1]], $this->history($delivery));
        // Direct handlers do not acknowledge the reserved database job.
        $this->pop()->fire();
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSent($delivery);
    }

    public function test_concurrent_known_failure_and_success_cannot_bypass_backoff(): void
    {
        $delivery = $this->queued();
        $results = $this->race([$this->payload('fail_write', $delivery), $this->payload('deliver', $delivery)]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        if ($statuses === ['sent', 'sent']) {
            $this->assertSent($delivery);
            $this->assertCount(3, $this->history($delivery));
        } else {
            $this->assertSame(['backoff', 'retryable_failure'], $statuses);
            $this->assertCount(3, $this->history($delivery));
            $this->assertDatabaseMissing('notifications', ['id' => PreventiveReminderNotification::id($delivery->id)]);
            $this->at('2027-02-10 09:01:00');
            $this->pop()->fire();
            $this->assertSent($delivery, 2);
        }
    }

    public function test_concurrent_orphan_recovery_creates_one_replacement_and_audit(): void
    {
        $delivery = $this->queued();
        $this->queueRows()->delete();
        $this->at('2027-02-10 09:15:00');
        $this->statuses($this->paired('recover', $delivery), ['recovered', 'recovery_exhausted']);
        $job = $this->queueRows()->sole();
        $audit = DB::table('maintenance_reminder_queue_recoveries')->where('delivery_id', $delivery->id)->sole();
        $this->assertSame((int) $job->id, (int) $audit->job_id);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->pop()->fire();
        $this->assertSent($delivery);
    }

    public function test_reserved_job_survives_process_exit_and_is_reclaimed_after_timeout(): void
    {
        $delivery = $this->queued();
        $results = $this->race([$this->payload('reserve_exit', $delivery)]);
        $this->statuses($results, ['reserved']);
        $this->assertNotNull($this->queueRows()->sole()->reserved_at);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->at('2027-02-10 09:01:59');
        $this->assertNull(Queue::connection(DeliverPreventiveReminderJob::CONNECTION)->pop(DeliverPreventiveReminderJob::QUEUE));
        $this->at('2027-02-10 09:02:01');
        $this->pop()->fire();
        $this->assertSent($delivery);
        $this->assertSame(0, $this->queueRows()->count());
    }

    public function test_commit_before_worker_ack_is_replayed_after_reservation_expiry(): void
    {
        $delivery = $this->queued();
        $this->statuses($this->race([$this->payload('commit_exit', $delivery)]), ['sent']);
        $this->assertSent($delivery);
        $this->assertNotNull($this->queueRows()->sole()->reserved_at);
        $this->at('2027-02-10 09:02:01');
        $this->pop()->fire();
        $this->assertSent($delivery);
        $this->assertCount(3, $this->history($delivery));
        $this->assertSame(0, $this->queueRows()->count());
    }

    public function test_concurrent_repeat_collection_after_actual_sent_creates_one_slot(): void
    {
        $delivery = $this->queued();
        $this->pop()->fire();
        $this->assertSent($delivery);
        $this->at('2027-02-17 09:00:00');
        $results = $this->paired('collect');
        $this->statuses($results, ['collected', 'collected']);
        $this->assertCount(1, array_merge($results[0]['delivery_ids'], $results[1]['delivery_ids']));
        $repeat = MaintenanceReminderDelivery::query()->where('signal_id', $delivery->signal_id)->where('repeat_slot', 1)->sole();
        $this->assertSame($delivery->recipient_user_id, $repeat->recipient_user_id);
        $this->assertSame(2, MaintenanceReminderDelivery::query()->where('signal_id', $delivery->signal_id)->count());
    }
}
