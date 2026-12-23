<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CollectPreventiveReminderIntents;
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

final class CollectPreventiveReminderIntentsTest extends TestCase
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

    /** Synthetic ledger outcome only; real inbox delivery is the D gate. */
    private function terminal(MaintenanceReminderDelivery $delivery, string $event = 'sent'): void
    {
        $at = CarbonImmutable::now('UTC')->startOfSecond();
        foreach (['queued' => 0, 'attempt_started' => 1] as $kind => $attempt) {
            $this->row(MaintenanceReminderEvent::class, [
                'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
                'event' => $kind, 'attempt_no' => $attempt, 'reason_code' => 'synthetic_ledger_fixture', 'created_at' => $at,
            ]);
        }
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => $event, 'attempt_no' => 1, 'terminal_slot' => 1, 'outcome_slot' => 1,
            'notification_id' => $event === 'sent' ? (string) Str::uuid() : null,
            'reason_code' => 'synthetic_ledger_fixture', 'created_at' => $at,
        ]);
    }

    public function test_current_expiry_creates_one_intent_and_keeps_both_recipient_sources(): void
    {
        [$profile, $req, , $doc, $config, $ga] = $this->fixture();
        $pic = $this->pic($profile, $ga);
        $before = DB::table('notifications')->count();
        $result = $this->collect($profile);
        $this->assertSame('collected', $result['status']);
        $this->assertCount(1, $result['signal_ids']);
        $this->assertCount(1, $result['delivery_ids']);
        $delivery = $this->delivery($result['delivery_ids'][0]);
        $signal = $delivery->signal;
        $this->assertSame('document_expiry', $signal->kind);
        $this->assertSame('expired', $signal->stage);
        $this->assertSame($doc->id, $signal->document_version_id);
        $this->assertSame($req->id, $signal->requirement_id);
        $this->assertSame($ga->id, $delivery->recipient_user_id);
        $this->assertSame($ga->id, $delivery->ga_user_id);
        $this->assertSame($pic, $delivery->pic_assignment_id);
        $this->assertSame($config->id, $delivery->config_version_id);
        $this->assertSame(0, $delivery->repeat_slot);
        $this->assertSame('2027-02-10', $delivery->scheduled_for->toDateString());
        $this->assertSame('2027-02-01', $signal->details['target_date']);
        $this->assertDatabaseCount('maintenance_reminder_events', 0);
        $this->assertSame($before, DB::table('notifications')->count());
        $again = $this->collect($profile);
        $this->assertSame($result['signal_ids'], $again['signal_ids']);
        $this->assertSame([], $again['delivery_ids']);
        $this->assertDatabaseCount('maintenance_reminder_signals', 1);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 1);
    }

    public function test_separate_ga_and_pic_and_other_company_mapping_are_not_mixed(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $pic = $this->recipient();
        $this->pic($profile, $pic);
        $other = $this->profile();
        $foreign = $this->recipient();
        $this->ga($this->config($other, ['enabled' => true]), $foreign->id);
        $result = $this->collect($profile);
        $this->assertCount(2, $result['delivery_ids']);
        $this->assertEqualsCanonicalizing([$ga->id, $pic->id],
            MaintenanceReminderDelivery::query()->pluck('recipient_user_id')->all());
        $this->assertDatabaseMissing('maintenance_reminder_deliveries', ['recipient_user_id' => $foreign->id]);
    }

    public function test_missing_disabled_and_invalid_config_fail_closed_without_signals(): void
    {
        $profile = $this->profile();
        $req = $this->requirement($profile);
        $this->ruleDecision($this->rule($req));
        $this->decision($this->document($req, ['expires_on' => '2027-02-01']));
        $this->assertSame('config_missing', $this->collect($profile)['status']);
        $this->config($profile);
        $this->assertSame('config_disabled', $this->collect($profile)['status']);
        $this->config($profile, ['effective_from' => '2027-02-01', 'enabled' => true]);
        $this->assertSame('config_invalid', $this->collect($profile)['status']);
        $this->assertDatabaseCount('maintenance_reminder_signals', 0);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 0);
    }

    public function test_scan_wib_boundary_and_inactive_asset(): void
    {
        [$profile] = $this->fixture();
        $this->at('2027-02-10 00:59:59');
        $this->assertSame('before_scan_or_profile_not_current', $this->collect($profile)['status']);
        $this->assertDatabaseCount('maintenance_reminder_signals', 0);
        $this->at('2027-02-10 01:00:00');
        $this->assertCount(1, $this->collect($profile)['delivery_ids']);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['is_active' => false]);
        $this->assertSame('ineligible_asset', $this->collect($profile)['status']);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 1);
    }

    public function test_no_eligible_recipient_records_one_blocked_event_per_local_day(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $pic = $this->recipient(false);
        $this->pic($profile, $pic);
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $first = $this->collect($profile);
        $this->assertCount(1, $first['blocked_event_ids']);
        $this->assertSame([], $first['delivery_ids']);
        $this->assertSame([], $this->collect($profile)['blocked_event_ids']);
        $this->at('2027-02-11 01:00:00');
        $this->assertCount(1, $this->collect($profile)['blocked_event_ids']);
        $this->assertDatabaseCount('maintenance_reminder_signals', 1);
        $this->assertDatabaseCount('maintenance_reminder_events', 2);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 0);
        $this->assertSame(['blocked_no_recipient'], MaintenanceReminderEvent::query()->distinct()->pluck('event')->all());
        $ga->givePermissionTo('maintenance.preventive-reminders.receive');
        $this->assertCount(1, $this->collect($profile)['delivery_ids']);
        $this->assertDatabaseCount('maintenance_reminder_events', 2);
    }

    public function test_latest_pic_removal_or_future_assignment_never_falls_back_to_old_recipient(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $old = $this->recipient();
        $future = $this->recipient();
        $this->pic($profile, $old);
        $this->pic($profile, null, '2027-02-01');
        $this->pic($profile, $future, '2027-03-01');
        $this->assertCount(1, $this->collect($profile)['delivery_ids']);
        $this->assertSame([$ga->id], MaintenanceReminderDelivery::query()->pluck('recipient_user_id')->all());
        $this->at('2027-03-01 01:00:00');
        $next = $this->collect($profile);
        $this->assertCount(1, $next['delivery_ids']);
        $this->assertSame($future->id, $this->delivery($next['delivery_ids'][0])->recipient_user_id);
        $this->assertDatabaseMissing('maintenance_reminder_deliveries', ['recipient_user_id' => $old->id]);
    }

    public function test_repeat_requires_success_and_seven_calendar_days_without_backfill_burst(): void
    {
        [$profile] = $this->fixture();
        $first = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->at('2027-02-18 09:00:00');
        $this->assertSame([], $this->collect($profile)['delivery_ids']); // still pending
        $this->terminal($first);
        $this->at('2027-02-24 09:00:00');
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
        $this->at('2027-02-25 01:00:00');
        $second = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->assertSame(1, $second->repeat_slot);
        $this->assertSame('2027-02-25', $second->scheduled_for->toDateString());
        $this->terminal($second);
        $this->at('2027-04-01 09:00:00');
        $late = $this->collect($profile);
        $this->assertCount(1, $late['delivery_ids']);
        $this->assertSame(2, $this->delivery($late['delivery_ids'][0])->repeat_slot);
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 3);
    }

    public function test_failed_terminal_requires_manual_review_not_an_automatic_repeat(): void
    {
        [$profile] = $this->fixture();
        $first = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->terminal($first, 'failed');
        $this->at('2027-04-01 09:00:00');
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 1);
    }

    public function test_stage_change_creates_new_signal_and_nonrepeat_stage_is_once_only(): void
    {
        [$profile] = $this->fixture(['expires_on' => '2027-02-20']);
        $warning = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->assertSame('expiring_soon', $warning->stage);
        $this->terminal($warning);
        $this->at('2027-02-18 09:00:00');
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
        $this->at('2027-02-20 01:00:00');
        $today = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->assertSame('expires_today', $today->stage);
        $this->assertSame(0, $today->repeat_slot);
        $this->at('2027-02-21 01:00:00');
        $expired = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->assertSame('expired', $expired->stage);
        $this->assertSame(0, $expired->repeat_slot);
        $this->assertCount(3, array_unique([$warning->signal_id, $today->signal_id, $expired->signal_id]));
    }

    public function test_new_config_does_not_reset_slot_and_new_recipient_gets_initial_intent(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $first = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $new = $this->recipient();
        $config = $this->config($profile, ['enabled' => true, 'effective_from' => '2027-03-01']);
        $this->ga($config, $ga->id);
        $this->ga($config, $new->id);
        $this->at('2027-03-01 01:00:00');
        $next = $this->collect($profile);
        $this->assertCount(1, $next['delivery_ids']);
        $delivery = $this->delivery($next['delivery_ids'][0]);
        $this->assertSame($new->id, $delivery->recipient_user_id);
        $this->assertSame(0, $delivery->repeat_slot);
        $this->assertSame($first->signal_id, $delivery->signal_id);
        $this->assertSame($config->id, $delivery->config_version_id);
    }

    public function test_pending_document_is_not_expiry_signal_but_independent_check_can_be_overdue(): void
    {
        [$profile, $req, $rule] = $this->fixture(approve: false);
        $this->assertSame([], $this->collect($profile)['signal_ids']);
        $check = $this->check($req, $rule);
        $this->checkDecision($check);
        $this->at('2027-08-01 09:00:00');
        $result = $this->collect($profile);
        $this->assertCount(1, $result['signal_ids']);
        $signal = MaintenanceReminderSignal::query()->findOrFail($result['signal_ids'][0]);
        $this->assertSame('document_check', $signal->kind);
        $this->assertSame('overdue', $signal->stage);
        $this->assertSame($check->id, $signal->check_id);
        $this->assertNull($signal->document_version_id);
    }

    public function test_verified_service_cycle_and_document_expiry_use_distinct_actual_resolvers(): void
    {
        [$profile] = $this->fixture();
        $plan = DB::table('maintenance_plans')->insertGetId([
            'vehicle_profile_id' => $profile->id, 'service_code' => 'routine_service',
            'created_by' => $profile->created_by, 'created_at' => '2026-12-11 01:00:00',
        ]);
        $version = DB::table('maintenance_plan_versions')->insertGetId([
            'plan_id' => $plan, 'effective_from' => '2027-01-01', 'service_name' => 'Synthetic service',
            'interval_km' => '10000.000', 'warning_km' => '1000.000',
            'published_by' => $profile->created_by, 'published_at' => '2026-12-11 02:00:00', 'reason' => 'Synthetic rule.',
        ]);
        $baseline = DB::table('maintenance_service_records')->insertGetId([
            'plan_id' => $plan, 'service_date' => '2027-01-02', 'source' => 'historical_service',
            'odometer_km' => '0.000', 'evidence_reference' => 'Synthetic reference.', 'notes' => 'Synthetic record.',
            'recorded_by' => $profile->created_by, 'verified_by' => User::factory()->create()->id,
            'verified_at' => '2027-01-02 01:00:00', 'created_at' => '2027-01-02 01:00:00',
        ]);
        $cycle = DB::table('maintenance_service_cycles')->insertGetId([
            'plan_id' => $plan, 'plan_version_id' => $version, 'baseline_service_id' => $baseline,
            'open_slot' => 1, 'opened_at' => '2027-01-02 01:00:00',
        ]);
        DB::table('maintenance_meter_readings')->insert([
            'vehicle_profile_id' => $profile->id, 'meter_type' => 'odometer_km', 'reading_value' => '10000.001',
            'source' => 'manual', 'recorded_by' => $profile->created_by,
            'measured_at' => '2027-02-09 01:00:00', 'created_at' => '2027-02-09 01:00:00',
            'updated_at' => '2027-02-09 01:00:00',
        ]);
        $result = $this->collect($profile);
        $this->assertCount(2, $result['signal_ids']);
        $this->assertCount(2, $result['delivery_ids']);
        $signal = MaintenanceReminderSignal::query()->where('kind', 'service')->sole();
        $this->assertSame('overdue', $signal->stage);
        $this->assertSame($plan, $signal->plan_id);
        $this->assertSame($cycle, $signal->cycle_id);
        $this->assertSame('10000.001', $signal->details['triggers']['odometer_km']['current']);
    }

    public function test_failed_intent_insert_rolls_back_signal_and_all_recipients(): void
    {
        [$profile] = $this->fixture();
        $this->pic($profile, $this->recipient());
        $dispatcher = MaintenanceReminderDelivery::getEventDispatcher();
        MaintenanceReminderDelivery::setEventDispatcher(clone $dispatcher);
        $inserts = 0;
        MaintenanceReminderDelivery::created(static function () use (&$inserts): void {
            if (++$inserts === 2) {
                throw new \RuntimeException('Synthetic second delivery failure.');
            }
        });
        try {
            try {
                $this->collect($profile);
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic second delivery failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceReminderDelivery::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('maintenance_reminder_signals', 0);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 0);
        $this->assertDatabaseCount('maintenance_reminder_events', 0);
        $this->assertCount(2, $this->collect($profile)['delivery_ids']);
    }
}
