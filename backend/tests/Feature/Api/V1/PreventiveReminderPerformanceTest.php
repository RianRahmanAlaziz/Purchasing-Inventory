<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Console\Commands\RunPreventiveReminders;
use Illuminate\Support\Facades\Cache;
use Illuminate\Console\Scheduling\Schedule;
use App\Domain\Maintenance\Actions\CollectPreventiveReminderIntents;
use App\Domain\Maintenance\Queries\PreventiveReminderHistory;
use App\Domain\Maintenance\Queries\PreventiveReminderInbox;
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

final class PreventiveReminderPerformanceTest extends TestCase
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

    private function fixture(array $documentChanges = [], bool $approve = true, ?User $recipient = null): array
    {
        $profile = $this->profile();
        $req = $this->requirement($profile);
        $rule = $this->rule($req);
        $this->ruleDecision($rule);
        $doc = $this->document($req, array_replace(['expires_on' => '2027-02-01'], $documentChanges));
        if ($approve) {
            $this->decision($doc);
        }
        $ga = $recipient ?? $this->recipient();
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


    /** Count database statements only; timings are diagnostic, not pass/fail. */
    private function measured(string $label, int $budget, callable $callback): mixed
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $start = hrtime(true);
        try {
            $result = $callback();
            $queries = count($connection->getQueryLog());
            $ms = (hrtime(true) - $start) / 1_000_000;
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        $this->assertLessThanOrEqual($budget, $queries, $label.' exceeded statement budget');
        fwrite(STDOUT, sprintf("\nReminder benchmark [%s]: %d queries, %.2f ms (budget %d)\n", $label, $queries, $ms, $budget));

        return $result;
    }

    public function test_history_and_inbox_queries_remain_bounded_with_120_actual_signals(): void
    {
        $ga = $this->recipient();
        $profiles = [];
        $sent = [];
        $pending = [];
        $queued = [];
        $signalIds = [];
        for ($i = 0; $i < 120; $i++) {
            [$profile] = $this->fixture(recipient: $ga);
            $profiles[] = $profile->id;
            $delivery = $this->pending($profile);
            $signalIds[] = $delivery->signal_id;
            if ($i < 60) {
                $this->assertSame('sent', $this->send($delivery)['status']);
                $sent[] = $delivery->id;
                if ($i < 30) {
                    DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))
                        ->update(['read_at' => now(), 'updated_at' => now()]);
                }
            } elseif ($i < 100) {
                $pending[] = $delivery->id;
            } else {
                $this->handoff($delivery);
                $queued[] = $delivery->id;
            }
        }
        $this->assertCount(120, array_unique($signalIds));
        $history = app(PreventiveReminderHistory::class);
        foreach (['sent' => $sent, 'pending' => $pending, 'queued' => $queued] as $status => $ids) {
            $pageNo = (int) ceil(count($ids) / 10);
            $page = $this->measured('delivery '.$status.' last page', 4, function () use ($history, $profiles, $status, $pageNo) {
                $page = $history->deliveries(['status' => $status, 'kind' => 'document_expiry', 'stage' => 'expired'])
                    ->whereIn('vehicle_profile_id', $profiles)->paginate(10, ['*'], 'page', $pageNo);
                foreach ($page->items() as $delivery) {
                    $this->assertSame($status, $delivery->ledger_status);
                    $this->assertSame('document_expiry', $delivery->signal->kind);
                }

                return $page;
            });
            $this->assertSame(count($ids), $page->total());
            $this->assertSame(array_reverse(array_slice($ids, 0, 10)), $page->getCollection()->pluck('id')->all());
        }
        $signals = $this->measured('signal history page 12', 3, function () use ($history, $profiles) {
            return $history->signals(['kind' => 'document_expiry', 'stage' => 'expired', 'has_blocked_history' => false])
                ->whereIn('vehicle_profile_id', $profiles)->paginate(10, ['*'], 'page', 12);
        });
        $this->assertSame(120, $signals->total());
        $this->assertSame(array_reverse(array_slice($signalIds, 0, 10)), $signals->getCollection()->pluck('id')->all());
        foreach ($signals->items() as $signal) {
            $this->assertSame(1, (int) $signal->deliveries_count);
            $this->assertSame(0, (int) $signal->blocked_events_count);
        }

        // Same timestamp for all actual sent notifications: exercise UUID
        // tie-breaker, independent of numeric delivery order.
        $inbox = app(PreventiveReminderInbox::class);
        $expected = array_map(fn ($id) => PreventiveReminderNotification::id($id), array_slice($sent, 30));
        rsort($expected, SORT_STRING);
        [$page, $unread] = $this->measured('personal unread inbox page 3', 4, function () use ($inbox, $ga) {
            return [
                $inbox->rows($ga)->whereNull('notifications.read_at')->paginate(10, ['*'], 'page', 3),
                $inbox->owned($ga)->whereNull('notifications.read_at')->count(),
            ];
        });
        $this->assertSame(30, $unread);
        $this->assertSame(30, $page->total());
        $this->assertSame(array_slice($expected, 20, 10), $page->getCollection()->pluck('id')->all());
        $all = $this->measured('personal full inbox page 6', 3, fn () => $inbox->rows($ga)->paginate(10, ['*'], 'page', 6));
        $this->assertSame(60, $all->total());
        $this->assertCount(10, $all->items());
        $this->assertSame(20, $this->queueRows()->count());
        $this->assertSame(0, $this->recoveries()->count());
    }

    public function test_recovery_checks_live_jobs_and_redrives_only_one_missing_job_under_bounded_statement_budget(): void
    {
        $deliveries = [];
        for ($i = 0; $i < 12; $i++) {
            $deliveries[] = $this->queued();
        }
        $missing = $deliveries[11];
        $tag = DeliverPreventiveReminderJob::class.':'.$missing->id;
        $this->assertSame(1, $this->queueRows()->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.displayName')) = ?", [$tag])->delete());
        $this->at('2027-02-10 09:15:00');
        $this->measured('12 queued recovery candidates (11 live, 1 missing)', 298, function () use ($deliveries): void {
            foreach ($deliveries as $delivery) {
                $this->recover($delivery);
            }
        });
        $audit = $this->recoveries()->sole();
        $this->assertSame($missing->id, (int) $audit->delivery_id);
        $this->assertSame(12, $this->queueRows()->count());
        $this->assertDatabaseHas('jobs', ['id' => $audit->job_id, 'queue' => DeliverPreventiveReminderJob::QUEUE]);
        $this->measured('12 recovery candidates rerun', 298, function () use ($deliveries): void {
            foreach ($deliveries as $delivery) {
                $this->recover($delivery);
            }
        });
        $this->assertSame(1, $this->recoveries()->count());
        $this->assertSame(12, $this->queueRows()->count());
        foreach ($deliveries as $delivery) {
            $this->assertSame([['queued', 0, null, null]], $this->history($delivery));
            $this->assertNoInbox($delivery);
        }
    }
}
