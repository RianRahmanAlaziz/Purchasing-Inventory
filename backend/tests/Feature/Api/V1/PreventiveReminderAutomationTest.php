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

final class PreventiveReminderAutomationTest extends TestCase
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
            'maintenance.preventive_reminders.automation_enabled' => true]);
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

    public function test_both_switches_are_required_and_disabled_runs_do_not_write(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $another = $this->fixture()[0];
        foreach ([[false, true], [true, false], [false, false]] as [$automation, $deliveryEnabled]) {
            config(['maintenance.preventive_reminders.automation_enabled' => $automation,
                'maintenance.preventive_reminders.delivery_enabled' => $deliveryEnabled]);
            $this->assertFalse(RunPreventiveReminders::enabled());
            $this->runCommand();
            $this->runCommand(true);
            $this->assertDatabaseCount('maintenance_reminder_signals', 1);
            $this->assertDatabaseCount('maintenance_reminder_deliveries', 1);
            $this->assertSame([], $this->history($delivery));
            $this->assertSame(0, $this->queueRows()->count());
        }
    }

    public function test_daily_scan_waits_until_exact_wib_boundary_and_includes_weekends(): void
    {
        [$profile] = $this->fixture();
        $this->at('2027-02-13 00:59:59'); // Saturday, 07:59:59 WIB.
        $this->runCommand();
        $this->assertDatabaseCount('maintenance_reminder_signals', 0);
        $this->assertSame(0, $this->queueRows()->count());
        $this->at('2027-02-13 01:00:00');
        $this->runCommand();
        $delivery = MaintenanceReminderDelivery::query()->sole();
        $this->assertSame('2027-02-13', $delivery->scheduled_for->toDateString());
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->assertSame(1, $this->queueRows()->count());
        $this->assertNoInbox($delivery);
    }

    public function test_daily_scan_handles_multiple_companies_and_is_idempotent(): void
    {
        [$one] = $this->fixture();
        [$two] = $this->fixture();
        $defaultJobs = DB::table('jobs')->where('queue', 'default')->count();
        $this->runCommand();
        $this->assertDatabaseCount('maintenance_reminder_signals', 2);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 2);
        $this->assertEqualsCanonicalizing([$one->id, $two->id],
            MaintenanceReminderDelivery::query()->pluck('vehicle_profile_id')->all());
        $this->assertSame(2, $this->queueRows()->count());
        $this->runCommand();
        $this->runCommand(true);
        $this->assertDatabaseCount('maintenance_reminder_events', 2);
        $this->assertSame(2, $this->queueRows()->count());
        $this->assertSame($defaultJobs, DB::table('jobs')->where('queue', 'default')->count());
    }

    public function test_pending_only_recovers_older_intent_before_daily_scan_without_new_collection(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->fixture();
        $this->at('2027-02-11 00:00:00');
        $this->runCommand(true);
        $this->assertDatabaseCount('maintenance_reminder_signals', 1);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 1);
        $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
        $this->assertSame(1, $this->queueRows()->count());
        $this->assertNoInbox($delivery);
    }

    public function test_pending_recovery_does_not_redrive_queued_terminal_or_future_intents(): void
    {
        [$one] = $this->fixture();
        $queued = $this->pending($one);
        $this->handoff($queued);
        [$two] = $this->fixture();
        $sent = $this->pending($two);
        $this->assertSame('sent', $this->send($sent)['status']);
        [$three] = $this->fixture();
        $future = $this->pending($three);
        DB::table('maintenance_reminder_deliveries')->where('id', $future->id)->update(['scheduled_for' => '2027-02-11']);
        [$four] = $this->fixture();
        $pending = $this->pending($four);
        $this->runCommand(true);
        $this->assertSame(2, $this->queueRows()->count());
        $this->assertSame([], $this->history($future));
        $this->assertSame([['queued', 0, null, null]], $this->history($queued));
        $this->assertSame([['queued', 0, null, null]], $this->history($pending));
        $this->assertSame([['attempt_started', 1, null, null], ['sent', 1, 1, 1]], $this->history($sent));
    }

    public function test_pending_recovery_hands_off_inactive_asset_for_fresh_worker_suppression(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['is_active' => false]);
        $this->runCommand(true);
        $this->assertSame(1, $this->queueRows()->count());
        $this->pop()->fire();
        $this->assertSame([['queued', 0, null, null], ['suppressed', 0, 1, 1]], $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_roster_skips_inactive_and_missing_config_and_logs_blocked_recipient(): void
    {
        [$inactive] = $this->fixture();
        DB::table('maintenance_assets')->where('id', $inactive->asset_id)->update(['is_active' => false]);
        $this->profile(); // no config
        [$blocked, , , , , $ga] = $this->fixture();
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $this->runCommand();
        $signal = MaintenanceReminderSignal::query()->sole();
        $this->assertSame($blocked->id, $signal->vehicle_profile_id);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 0);
        $this->assertDatabaseHas('maintenance_reminder_events', ['signal_id' => $signal->id, 'event' => 'blocked_no_recipient']);
        $this->assertSame(0, $this->queueRows()->count());
        $this->runCommand();
        $this->assertDatabaseCount('maintenance_reminder_events', 1);
    }

    public function test_shared_lock_blocks_both_modes_and_releases_after_run(): void
    {
        $this->fixture();
        $lock = Cache::lock(RunPreventiveReminders::LOCK_KEY, 3600);
        $this->assertTrue($lock->get());
        try {
            $this->runCommand();
            $this->runCommand(true);
            $this->assertDatabaseCount('maintenance_reminder_signals', 0);
            $this->assertSame(0, $this->queueRows()->count());
        } finally {
            $lock->release();
        }
        $this->runCommand();
        $this->assertSame(1, $this->queueRows()->count());
        $again = Cache::lock(RunPreventiveReminders::LOCK_KEY, 3600);
        $this->assertTrue($again->get());
        $again->release();
    }

    public function test_collection_error_isolated_per_profile_and_returns_nonzero(): void
    {
        [$bad] = $this->fixture();
        [$good] = $this->fixture();
        $dispatcher = MaintenanceReminderSignal::getEventDispatcher();
        MaintenanceReminderSignal::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderSignal::created(static function (MaintenanceReminderSignal $signal) use ($bad): void {
            if ($signal->vehicle_profile_id === $bad->id) {
                throw new \RuntimeException('Synthetic collection error.');
            }
        });
        try {
            $this->runCommand(false, 1);
        } finally {
            MaintenanceReminderSignal::setEventDispatcher($dispatcher);
        }
        $this->assertSame($good->id, MaintenanceReminderDelivery::query()->sole()->vehicle_profile_id);
        $this->assertSame(1, $this->queueRows()->count());
        $this->runCommand();
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 2);
        $this->assertSame(2, $this->queueRows()->count());
    }

    public function test_handoff_error_preserves_pending_intent_and_other_handoffs_continue(): void
    {
        [$one] = $this->fixture();
        [$two] = $this->fixture();
        $bad = $this->pending($one);
        $good = $this->pending($two);
        $dispatcher = MaintenanceReminderEvent::getEventDispatcher();
        MaintenanceReminderEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event) use ($bad): void {
            if ($event->event === 'queued' && $event->delivery_id === $bad->id) {
                throw new \RuntimeException('Synthetic handoff failure.');
            }
        });
        try {
            $this->runCommand(true, 1);
        } finally {
            MaintenanceReminderEvent::setEventDispatcher($dispatcher);
        }
        $this->assertSame([], $this->history($bad));
        $this->assertSame([['queued', 0, null, null]], $this->history($good));
        $this->assertSame(1, $this->queueRows()->count());
        $this->runCommand(true);
        $this->assertSame([['queued', 0, null, null]], $this->history($bad));
        $this->assertSame(2, $this->queueRows()->count());
    }

    public function test_scheduled_events_are_daily_wib_and_five_minute_pending_with_overlap_protection(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy('description');
        $daily = $events->get('maintenance-preventive-reminders-daily');
        $pending = $events->get('maintenance-preventive-reminders-pending');
        $this->assertNotNull($daily);
        $this->assertNotNull($pending);
        $this->assertSame('0 8 * * *', $daily->expression);
        $this->assertSame('*/5 * * * *', $pending->expression);
        $this->assertSame('Asia/Jakarta', $daily->timezone);
        $this->assertSame('Asia/Jakarta', $pending->timezone);
        $this->assertTrue($daily->withoutOverlapping);
        $this->assertTrue($pending->withoutOverlapping);
        $this->assertStringContainsString('--pending-only', $pending->command);
        config(['maintenance.preventive_reminders.automation_enabled' => false]);
        $this->assertFalse($daily->filtersPass(app()));
        $this->assertFalse($pending->filtersPass(app()));
    }
}
