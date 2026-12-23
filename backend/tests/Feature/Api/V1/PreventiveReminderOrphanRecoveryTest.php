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

final class PreventiveReminderOrphanRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['maintenance.preventive_reminders.delivery_enabled' => true,
            'maintenance.preventive_reminders.automation_enabled' => true,
            'maintenance.preventive_reminders.orphan_recovery_enabled' => true,
            'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => DB::getDefaultConnection(),
            'queue.failed.table' => 'failed_jobs']);
    }

    private function profile(): MaintenanceVehicleProfile
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT Document '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->company_id = $company->id;
        $asset->sequence_number = 1;
        $asset->asset_code = 'DOC-'.Str::upper(Str::random(16));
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

    private function assertMysqlError(array $codes, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected MySQL constraint violation.');
        } catch (QueryException $exception) {
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $codes);
        }
    }

    private function check(MaintenanceDocumentRequirement $req, MaintenanceDocumentRuleVersion $rule, ?MaintenanceDocumentVersion $doc = null, array $changes = []): MaintenanceDocumentCheck
    {
        return $this->row(MaintenanceDocumentCheck::class, array_replace([
            'requirement_id' => $req->id, 'rule_version_id' => $rule->id,
            'document_version_id' => $doc?->id, 'check_date' => '2027-01-15',
            'result' => 'issues_found', 'evidence_reference' => 'Synthetic check evidence.',
            'notes' => 'Synthetic observation.', 'checked_by' => $req->created_by,
            'created_at' => '2027-01-15 02:00:00',
        ], $changes));
    }

    private function checkDecision(MaintenanceDocumentCheck $check, array $changes = []): MaintenanceDocumentCheckDecision
    {
        return $this->row(MaintenanceDocumentCheckDecision::class, array_replace([
            'requirement_id' => $check->requirement_id, 'check_id' => $check->id,
            'checked_by' => $check->checked_by, 'decision' => 'approved',
            'decided_by' => User::factory()->create(['is_active' => true])->id,
            'decided_at' => '2027-01-15 03:00:00', 'reason' => 'Synthetic independent review.',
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

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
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

    private function pic(MaintenanceVehicleProfile $profile, ?User $user, string $effective = '2027-01-01'): int
    {
        return DB::table('maintenance_vehicle_pic_assignments')->insertGetId([
            'vehicle_profile_id' => $profile->id, 'user_id' => $user?->id, 'effective_from' => $effective,
            'changed_by' => $profile->created_by, 'reason' => 'Synthetic PIC assignment.',
            'created_at' => '2026-12-11 03:00:00',
        ]);
    }

    private function fixture(array $documentChanges = [], bool $approve = true): array
    {
        $profile = $this->profile();
        $req = $this->requirement($profile);
        $rule = $this->rule($req);
        $this->ruleDecision($rule);
        $doc = $this->document($req, array_replace(['expires_on' => '2027-02-01'], $documentChanges));
        if ($approve) {
            $this->decision($doc);
        }
        $ga = $this->recipient();
        $config = $this->config($profile, ['enabled' => true]);
        $this->ga($config, $ga->id);

        return [$profile, $req, $rule, $doc, $config, $ga];
    }

    private function collect(MaintenanceVehicleProfile $profile): array
    {
        return app(CollectPreventiveReminderIntents::class)->collect($profile->id);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    }

    private function delivery(int $id): MaintenanceReminderDelivery
    {
        return MaintenanceReminderDelivery::query()->findOrFail($id);
    }

    private function send(MaintenanceReminderDelivery $delivery): array
    {
        return app(DeliverPreventiveReminder::class)->deliver($delivery->id);
    }

    private function pending(MaintenanceVehicleProfile $profile): MaintenanceReminderDelivery
    {
        return $this->delivery($this->collect($profile)['delivery_ids'][0]);
    }

    private function inboxData(MaintenanceReminderDelivery $delivery): array
    {
        $row = DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))->sole();

        return json_decode($row->data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertNoInbox(MaintenanceReminderDelivery $delivery): void
    {
        $this->assertDatabaseMissing('notifications', ['id' => PreventiveReminderNotification::id($delivery->id)]);
    }

    private function attempt(MaintenanceReminderDelivery $delivery): array
    {
        return app(DeliverPreventiveReminder::class)->deliverWithRetry($delivery->id);
    }

    private function failing(callable $callback): mixed
    {
        $dispatcher = MaintenanceReminderEvent::getEventDispatcher();
        MaintenanceReminderEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event): void {
            if ($event->event === 'sent') {
                throw new \RuntimeException('Synthetic notification write failure, not public.');
            }
        });
        try {
            return $callback();
        } finally {
            MaintenanceReminderEvent::setEventDispatcher($dispatcher);
        }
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

    private function handoff(MaintenanceReminderDelivery $delivery): void
    {
        // DatabaseTransactions keeps a fixture transaction open; the
        // Laravel test transaction manager executes afterCommit callbacks
        // when this application transaction returns to the fixture level.
        DB::transaction(function () use ($delivery): void {
            $this->assertSame('deferred_until_commit', app(QueuePreventiveReminder::class)->request($delivery->id));
        });
    }

    private function pop(): \Illuminate\Contracts\Queue\Job
    {
        $job = Queue::connection(DeliverPreventiveReminderJob::CONNECTION)->pop(DeliverPreventiveReminderJob::QUEUE);
        $this->assertNotNull($job);

        return $job;
    }

    private const COMMAND = 'maintenance:preventive-reminders';

    private function runCommand(bool $pendingOnly = false, int $exit = 0): void
    {
        $this->artisan(self::COMMAND, $pendingOnly ? ['--pending-only' => true] : [])->assertExitCode($exit);
    }

    private function queued(): MaintenanceReminderDelivery
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);

        return $delivery;
    }

    private function recoveries(): \Illuminate\Database\Query\Builder
    {
        return DB::table('maintenance_reminder_queue_recoveries');
    }

    private function recover(MaintenanceReminderDelivery $delivery): void
    {
        DB::transaction(function () use ($delivery): void {
            $this->assertSame('deferred_until_commit', app(QueuePreventiveReminder::class)->recover($delivery->id));
        });
    }

    public function test_recovery_is_separately_opt_in_and_does_not_change_pending_history(): void
    {
        $delivery = $this->queued();
        $this->queueRows()->delete(); // simulate loss of committed queue row
        $this->at('2027-02-10 09:15:00');
        foreach (['orphan_recovery_enabled', 'automation_enabled', 'delivery_enabled'] as $switch) {
            config(['maintenance.preventive_reminders.'.$switch => false]);
            $this->assertSame('disabled', app(QueuePreventiveReminder::class)->recover($delivery->id));
            $this->runCommand(true);
            $this->assertSame(0, $this->recoveries()->count());
            $this->assertSame(0, $this->queueRows()->count());
            config(['maintenance.preventive_reminders.'.$switch => true]);
        }
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
    }

    public function test_lost_job_recovers_at_exact_grace_boundary_and_delivers_once(): void
    {
        $delivery = $this->queued();
        $oldId = $this->queueRows()->sole()->id;
        $this->queueRows()->delete();
        $this->at('2027-02-10 09:14:59');
        $this->runCommand(true);
        $this->assertSame(0, $this->queueRows()->count());
        $this->at('2027-02-10 09:15:00');
        $this->runCommand(true);
        $job = $this->queueRows()->sole();
        $audit = $this->recoveries()->sole();
        $this->assertSame($delivery->id, (int) $audit->delivery_id);
        $this->assertSame((int) $job->id, (int) $audit->job_id);
        $this->assertNotSame((int) $oldId, (int) $job->id);
        $this->assertSame('2027-02-10 09:15:00', $audit->created_at);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->runCommand(true);
        $this->assertSame(1, $this->queueRows()->count());
        $this->pop()->fire();
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([['queued', 0, null, null], ['attempt_started', 1, null, null], ['sent', 1, 1, 1]], $this->history($delivery));
        $this->assertSame(1, DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))->count());
        $this->at('2027-02-10 10:00:00');
        $this->runCommand(true);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(1, $this->recoveries()->count());
    }

    public function test_redrive_budget_cannot_reset_after_second_loss(): void
    {
        $delivery = $this->queued();
        $this->queueRows()->delete();
        $this->at('2027-02-10 09:15:00');
        $this->recover($delivery);
        $this->assertSame(1, $this->recoveries()->count());
        $this->queueRows()->delete();
        $this->at('2027-02-11 09:00:00');
        $this->runCommand(true);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(1, $this->recoveries()->count());
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_existing_ready_delayed_and_reserved_jobs_never_redrive(): void
    {
        $delivery = $this->queued();
        $this->at('2027-02-10 10:00:00');
        $now = CarbonImmutable::now('UTC')->timestamp;
        foreach ([
            ['reserved_at' => null, 'available_at' => $now - 1],
            ['reserved_at' => null, 'available_at' => $now + 3600],
            ['reserved_at' => $now - 10, 'available_at' => $now - 1],
            ['reserved_at' => $now - 600, 'available_at' => $now - 1],
        ] as $changes) {
            $this->queueRows()->update($changes);
            $this->runCommand(true);
            $this->assertSame(1, $this->queueRows()->count());
            $this->assertSame(0, $this->recoveries()->count());
        }
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
    }

    public function test_failed_transport_record_blocks_automatic_redrive(): void
    {
        $delivery = $this->queued();
        $job = $this->queueRows()->sole();
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        DB::table('failed_jobs')->insert([
            'uuid' => $payload['uuid'], 'connection' => DeliverPreventiveReminderJob::CONNECTION,
            'queue' => DeliverPreventiveReminderJob::QUEUE, 'payload' => $job->payload,
            'exception' => 'Synthetic infrastructure failure', 'failed_at' => now(),
        ]);
        $this->queueRows()->delete();
        $this->at('2027-02-10 10:00:00');
        $this->runCommand(true);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(0, $this->recoveries()->count());
        $this->assertDatabaseHas('failed_jobs', ['uuid' => $payload['uuid']]);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
    }

    public function test_uninspectable_failure_store_fails_closed(): void
    {
        $delivery = $this->queued();
        $this->queueRows()->delete();
        $this->at('2027-02-10 09:15:00');
        config(['queue.failed.driver' => 'null']);
        $this->runCommand(true);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(0, $this->recoveries()->count());
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
    }

    public function test_recovery_after_known_failure_preserves_attempt_budget_and_backoff(): void
    {
        $delivery = $this->queued();
        $this->failing(fn () => $this->pop()->fire());
        $this->assertSame([['queued', 0, null, null], ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1]], $this->history($delivery));
        $this->queueRows()->delete();
        $this->at('2027-02-10 09:00:59');
        $this->runCommand(true);
        $this->assertSame(0, $this->queueRows()->count());
        $this->at('2027-02-10 09:15:00');
        $this->runCommand(true);
        $this->assertSame(1, $this->recoveries()->count());
        $this->pop()->fire();
        $this->assertSame(['sent', 2, 1, 1], $this->history($delivery)[4]);
        $this->assertSame(1, DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))->count());
    }

    public function test_inconsistent_unfinished_attempt_requires_reconciliation(): void
    {
        $delivery = $this->queued();
        $this->queueRows()->delete();
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => 'attempt_started', 'attempt_no' => 1, 'reason_code' => 'synthetic_unfinished',
            'created_at' => now(),
        ]);
        $this->at('2027-02-10 09:15:00');
        $this->runCommand(true, 1);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(0, $this->recoveries()->count());
        $this->assertCount(2, $this->history($delivery));
    }

    public function test_paused_job_is_recovered_only_after_explicit_resume(): void
    {
        $delivery = $this->queued();
        config(['maintenance.preventive_reminders.delivery_enabled' => false]);
        $this->pop()->fire();
        $this->assertSame(0, $this->queueRows()->count());
        $this->at('2027-02-10 09:15:00');
        $this->runCommand(true);
        $this->assertSame(0, $this->recoveries()->count());
        config(['maintenance.preventive_reminders.delivery_enabled' => true]);
        $this->runCommand(true);
        $this->assertSame(1, $this->recoveries()->count());
        $this->pop()->fire();
        $this->assertSame(['sent', 1, 1, 1], $this->history($delivery)[2]);
    }

    public function test_queue_redrive_and_recovery_audit_rollback_together(): void
    {
        $delivery = $this->queued();
        $this->queueRows()->delete();
        $this->at('2027-02-10 09:15:00');
        $fail = true;
        DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $event) use (&$fail): void {
            if ($fail && str_contains(strtolower($event->sql), 'insert into') && str_contains($event->sql, 'maintenance_reminder_queue_recoveries')) {
                throw new \RuntimeException('Synthetic recovery audit failure.');
            }
        });
        try {
            $this->runCommand(true, 1);
        } finally {
            $fail = false;
        }
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(0, $this->recoveries()->count());
        $this->runCommand(true);
        $this->assertSame(1, $this->queueRows()->count());
        $this->assertSame(1, $this->recoveries()->count());
    }

    public function test_terminal_and_future_intents_are_not_recovered_and_other_queue_is_untouched(): void
    {
        $terminal = $this->queued();
        $this->pop()->fire();
        $future = $this->queued();
        $row = $this->queueRows()->sole();
        DB::table('jobs')->where('id', $row->id)->update(['queue' => 'default']);
        DB::table('maintenance_reminder_deliveries')->where('id', $future->id)->update(['scheduled_for' => '2027-02-11']);
        $this->at('2027-02-10 10:00:00');
        $this->runCommand(true);
        $this->assertSame(0, $this->recoveries()->count());
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertDatabaseHas('jobs', ['id' => $row->id, 'queue' => 'default']);
        $this->assertSame(['sent', 1, 1, 1], $this->history($terminal)[2]);
        $this->assertSame([['queued', 0, null, null]], $this->history($future));
    }
}
