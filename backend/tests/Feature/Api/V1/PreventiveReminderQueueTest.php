<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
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

final class PreventiveReminderQueueTest extends TestCase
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
        config(['maintenance.preventive_reminders.delivery_enabled' => true]);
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

    public function test_initial_handoff_runs_after_commit_and_is_atomic_and_idempotent(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        DB::transaction(function () use ($delivery): void {
            $this->assertSame('deferred_until_commit', app(QueuePreventiveReminder::class)->request($delivery->id));
            $this->assertSame(0, $this->queueRows()->count());
            $this->assertSame([], $this->history($delivery));
        });
        $row = $this->queueRows()->sole();
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(DeliverPreventiveReminderJob::class.':'.$delivery->id, $payload['displayName']);
        $this->assertSame(20, $payload['maxTries']);
        $this->assertSame(60, $payload['timeout']);
        $this->assertSame(3, $payload['maxExceptions']);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->handoff($delivery);
        $this->assertSame(1, $this->queueRows()->count());
        $this->assertCount(1, $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_rollback_discards_after_commit_callback(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        try {
            DB::transaction(function () use ($delivery): void {
                app(QueuePreventiveReminder::class)->request($delivery->id);
                throw new \LogicException('Synthetic caller rollback.');
            });
            $this->fail('Expected caller rollback.');
        } catch (\LogicException $exception) {
            $this->assertSame('Synthetic caller rollback.', $exception->getMessage());
        }
        // A later unrelated commit must not run the discarded callback.
        DB::transaction(static fn () => null);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([], $this->history($delivery));
    }

    public function test_queue_event_write_failure_rolls_back_actual_job_and_can_retry_handoff(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $dispatcher = MaintenanceReminderEvent::getEventDispatcher();
        MaintenanceReminderEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event): void {
            if ($event->event === 'queued') {
                throw new \RuntimeException('Synthetic queued audit failure.');
            }
        });
        try {
            try {
                $this->handoff($delivery);
                $this->fail('Expected handoff rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic queued audit failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceReminderEvent::setEventDispatcher($dispatcher);
        }
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([], $this->history($delivery));
        $this->handoff($delivery);
        $this->assertSame(1, $this->queueRows()->count());
        $this->assertCount(1, $this->history($delivery));
    }

    public function test_disabled_or_future_handoff_does_not_create_job_or_queued_event(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        config(['maintenance.preventive_reminders.delivery_enabled' => false]);
        $this->assertSame('disabled', app(QueuePreventiveReminder::class)->request($delivery->id));
        config(['maintenance.preventive_reminders.delivery_enabled' => true]);
        DB::table('maintenance_reminder_deliveries')->where('id', $delivery->id)->update(['scheduled_for' => '2027-02-11']);
        $this->handoff($delivery);
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([], $this->history($delivery));
        $this->at('2027-02-11 01:00:00');
        $this->handoff($delivery);
        $this->assertSame(1, $this->queueRows()->count());
    }

    public function test_wrong_queue_driver_or_unsafe_timeout_is_rejected_without_ledger_claim(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        config(['queue.connections.maintenance_reminders.retry_after' => 60]);
        try {
            $this->handoff($delivery);
            $this->fail('Expected unsafe queue conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertStringContainsString('retry_after', $exception->getMessage());
        }
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([], $this->history($delivery));
        config(['queue.connections.maintenance_reminders.retry_after' => 120]);
    }

    public function test_real_database_queue_job_executes_and_duplicate_job_replays_terminal(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        $job = $this->pop();
        $job->fire();
        $this->assertTrue($job->isDeleted());
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([
            ['queued', 0, null, null], ['attempt_started', 1, null, null], ['sent', 1, 1, 1],
        ], $this->history($delivery));
        // Simulate duplicate execution independent of transport.
        (new DeliverPreventiveReminderJob($delivery->id))->handle(app(DeliverPreventiveReminder::class));
        $this->assertCount(3, $this->history($delivery));
        $this->assertSame(1, DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))->count());
        $this->handoff($delivery);
        $this->assertSame(0, $this->queueRows()->count());
    }

    public function test_retryable_failure_releases_real_database_job_until_durable_backoff(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        $first = $this->pop();
        $this->failing(fn () => $first->fire());
        $this->assertTrue($first->isReleased());
        $row = $this->queueRows()->sole();
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame(CarbonImmutable::parse('2027-02-10 09:01:00', 'UTC')->timestamp, (int) $row->available_at);
        $this->assertNoInbox($delivery);
        $this->at('2027-02-10 09:00:59');
        $this->assertNull(Queue::connection(DeliverPreventiveReminderJob::CONNECTION)->pop(DeliverPreventiveReminderJob::QUEUE));
        $this->at('2027-02-10 09:01:00');
        $second = $this->pop();
        $second->fire();
        $this->assertTrue($second->isDeleted());
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([
            ['queued', 0, null, null], ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1],
            ['attempt_started', 2, null, null], ['sent', 2, 1, 1],
        ], $this->history($delivery));
    }

    public function test_early_duplicate_job_respects_persisted_backoff_without_new_attempt(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        $this->failing(fn () => $this->pop()->fire());
        $this->at('2027-02-10 09:00:30');
        $job = (new DeliverPreventiveReminderJob($delivery->id))->withFakeQueueInteractions();
        $job->handle(app(DeliverPreventiveReminder::class));
        $job->assertReleased(30);
        $this->assertCount(3, $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_terminal_failure_does_not_release_transport_or_create_new_intent(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $limited = $this->config($profile, ['effective_from' => '2027-02-01', 'enabled' => true, 'max_attempts' => 1]);
        $this->ga($limited, $ga->id);
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        $job = $this->pop();
        $this->failing(fn () => $job->fire());
        $this->assertTrue($job->isDeleted());
        $this->assertFalse($job->isReleased());
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame(['failed', 1, 1, 1], $this->history($delivery)[2]);
        $this->assertNoInbox($delivery);
        $this->at('2027-03-01 09:00:00');
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
    }

    public function test_worker_revalidates_recipient_and_suppresses_stale_delivery(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $job = $this->pop();
        $job->fire();
        $this->assertTrue($job->isDeleted());
        $this->assertSame([['queued', 0, null, null], ['suppressed', 0, 1, 1]], $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_worker_disabled_after_handoff_leaves_nonterminal_for_recovery(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        config(['maintenance.preventive_reminders.delivery_enabled' => false]);
        $job = $this->pop();
        $job->fire();
        $this->assertTrue($job->isDeleted());
        $this->assertSame(0, $this->queueRows()->count());
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->assertNoInbox($delivery);
        config(['maintenance.preventive_reminders.delivery_enabled' => true]);
        // Initial handoff is not recovery: it must not blindly duplicate jobs.
        $this->handoff($delivery);
        $this->assertSame(0, $this->queueRows()->count());
    }

    public function test_transport_failure_callback_does_not_fabricate_terminal_delivery(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->handoff($delivery);
        $job = new DeliverPreventiveReminderJob($delivery->id);
        Log::spy();
        $job->failed(new \RuntimeException('Synthetic sensitive infrastructure detail'));
        Log::shouldHaveReceived('warning')->once()->with('maintenance_reminder_transport_failed', [
            'delivery_id' => $delivery->id, 'exception_type' => \RuntimeException::class,
        ]);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->assertNoInbox($delivery);
        $this->assertSame([60, 300, 900], $job->backoff());
    }

    public function test_job_without_committed_handoff_is_rejected(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        try {
            (new DeliverPreventiveReminderJob($delivery->id))->handle(app(DeliverPreventiveReminder::class));
            $this->fail('Expected missing handoff conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertStringContainsString('handoff', $exception->getMessage());
        }
        $this->assertSame([], $this->history($delivery));
        $this->assertNoInbox($delivery);
    }
}
