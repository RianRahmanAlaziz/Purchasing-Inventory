<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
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

final class MaintenancePreventiveReminderSchemaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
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
        $asset->registered_at = now();
        $asset->is_active = true;
        $asset->save();

        $profile = new MaintenanceVehicleProfile();
        $profile->asset_id = $asset->id;
        $profile->meter_mode = 'odometer_km';
        $profile->created_by = $actor->id;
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

    private function signal(MaintenanceDocumentRequirement $req, array $changes = []): MaintenanceReminderSignal
    {
        $doc = $this->document($req);
        $profile = $req->vehicleProfile;
        return $this->row(MaintenanceReminderSignal::class, array_replace([
            'signal_key' => hash('sha256', (string) Str::uuid()),
            'owner_company_id' => $profile->asset->company_id,
            'vehicle_profile_id' => $profile->id, 'asset_id' => $profile->asset_id,
            'kind' => 'document_expiry', 'stage' => 'expired',
            'requirement_id' => $req->id, 'document_version_id' => $doc->id,
            'as_of_date' => '2027-06-02', 'created_at' => '2027-06-02 01:00:00',
            'details' => ['target_date' => '2027-06-01'],
        ], $changes));
    }

    private function delivery(MaintenanceReminderSignal $signal, MaintenanceReminderConfigVersion $config, int $recipient, array $changes = []): MaintenanceReminderDelivery
    {
        return $this->row(MaintenanceReminderDelivery::class, array_replace([
            'signal_id' => $signal->id, 'owner_company_id' => $signal->owner_company_id,
            'vehicle_profile_id' => $signal->vehicle_profile_id, 'stage' => $signal->stage,
            'config_version_id' => $config->id, 'recipient_user_id' => $recipient, 'ga_user_id' => $recipient,
            'scheduled_for' => '2027-06-02', 'created_at' => '2027-06-02 01:00:00',
        ], $changes));
    }

    private function event(MaintenanceReminderSignal $signal, ?MaintenanceReminderDelivery $delivery, array $changes = []): MaintenanceReminderEvent
    {
        return $this->row(MaintenanceReminderEvent::class, array_replace([
            'signal_id' => $signal->id, 'delivery_id' => $delivery?->id,
            'event' => 'queued', 'reason_code' => 'synthetic_event', 'created_at' => '2027-06-02 01:00:01',
        ], $changes));
    }

    private function context(string $stage = 'expired'): array
    {
        $req = $this->requirement();
        $config = $this->config($req->vehicleProfile, ['enabled' => true]);
        $ga = $this->ga($config);
        $signal = $this->signal($req, ['stage' => $stage]);

        return [$req, $config, $ga, $signal];
    }

    public function test_no_implicit_configuration_or_dispatch_and_guarded_models(): void
    {
        $before = DB::table('notifications')->count();
        $this->requirement();
        foreach ([MaintenanceReminderConfigVersion::class, MaintenanceReminderGaRecipient::class,
            MaintenanceReminderSignal::class, MaintenanceReminderDelivery::class, MaintenanceReminderEvent::class] as $class) {
            $model = new $class();
            $this->assertTrue(Schema::hasTable($model->getTable()));
            $this->assertSame(['*'], $model->getGuarded());
            $this->assertDatabaseCount($model->getTable(), 0);
        }
        $this->assertSame($before, DB::table('notifications')->count());
    }

    public function test_config_is_disabled_by_default_versioned_per_company_and_has_confirmed_policy(): void
    {
        $profile = $this->profile();
        $config = $this->config($profile);
        $this->assertFalse($config->enabled);
        $this->assertSame('in_app', $config->channel);
        $this->assertSame('Asia/Jakarta', $config->timezone);
        $this->assertSame('08:00', $config->scan_time);
        $this->assertSame(7, $config->repeat_days);
        $this->assertSame(3, $config->max_attempts);
        $this->assertSame($profile->asset->company_id, $config->company->id);
        $this->assertCount(0, $config->gaRecipients);
        $this->assertMysqlError([1062], fn () => $this->config($profile));
        $next = $this->config($profile, ['effective_from' => '2027-02-01', 'enabled' => true]);
        $this->assertTrue($next->enabled);
        $this->assertFalse($config->fresh()->enabled);
        $this->assertNotSame($config->id, $this->config($this->profile())->id);
    }

    public function test_config_constraints_reject_unapproved_channel_cadence_and_unbounded_attempts(): void
    {
        $profile = $this->profile();
        foreach ([['channel' => 'email'], ['timezone' => 'UTC'], ['scan_time' => '09:00'],
            ['repeat_days' => 1], ['max_attempts' => 0], ['max_attempts' => 11], ['reason' => '   ']] as $changes) {
            $this->assertMysqlError([3819, 4025], fn () => $this->config($profile, $changes));
        }
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
    }

    public function test_explicit_ga_mapping_is_unique_per_configuration_and_restricts_unknown_users(): void
    {
        $profile = $this->profile();
        $config = $this->config($profile);
        $ga = $this->ga($config);
        $this->assertSame($config->id, $ga->configVersion->id);
        $this->assertSame($config->published_by, $ga->user->id);
        $this->assertMysqlError([1062], fn () => $this->ga($config));
        $this->assertMysqlError([1452], fn () => $this->ga($config, 999999999));
        $next = $this->config($profile, ['effective_from' => '2027-02-01']);
        $this->assertNotSame($ga->id, $this->ga($next)->id);
    }

    public function test_signal_kind_shape_scope_and_natural_identity_constraints(): void
    {
        [$req, , , $signal] = $this->context();
        $this->assertSame($req->id, $signal->requirement->id);
        $this->assertSame($signal->document_version_id, $signal->documentVersion->id);
        $this->assertArrayNotHasKey('signal_key', $signal->toArray());
        $this->assertArrayNotHasKey('details', $signal->toArray());
        $this->assertMysqlError([1062], fn () => $this->signal($req, ['signal_key' => $signal->signal_key]));
        $this->assertMysqlError([1062], fn () => $this->signal($req, ['document_version_id' => $signal->document_version_id]));
        $this->assertMysqlError([3819, 4025], fn () => $this->signal($req, ['stage' => 'overdue']));
        $this->assertMysqlError([3819, 4025], fn () => $this->signal($req, ['document_version_id' => null]));
        $this->assertMysqlError([3819, 4025], fn () => $this->signal($req, ['kind' => 'service']));
        $other = $this->requirement();
        $foreign = $this->document($other);
        $this->assertMysqlError([1452], fn () => $this->signal($req, ['document_version_id' => $foreign->id]));
        $this->assertMysqlError([1452], fn () => $this->signal($req, ['asset_id' => $other->vehicleProfile->asset_id]));
        $check = $this->check($req, $this->rule($req));
        $checkSignal = $this->signal($req, [
            'kind' => 'document_check', 'stage' => 'overdue', 'document_version_id' => null, 'check_id' => $check->id,
        ]);
        $this->assertSame($check->id, $checkSignal->check->id);
        $this->assertNotSame($signal->id, $checkSignal->id);
    }

    public function test_service_signal_requires_matching_plan_cycle_and_profile(): void
    {
        $req = $this->requirement();
        $profile = $req->vehicleProfile;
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
            'opened_at' => '2027-01-02 01:00:00',
        ]);
        $shape = ['kind' => 'service', 'stage' => 'overdue', 'requirement_id' => null,
            'document_version_id' => null, 'plan_id' => $plan, 'cycle_id' => $cycle];
        $signal = $this->signal($req, $shape);
        $this->assertSame($plan, $signal->plan->id);
        $this->assertSame($cycle, $signal->cycle->id);
        $this->assertMysqlError([1062], fn () => $this->signal($req, $shape));
        $this->assertMysqlError([1452], fn () => $this->signal($this->requirement(), $shape));
        $this->assertMysqlError([1452], fn () => $this->signal($req, array_replace($shape, ['cycle_id' => 999999999])));
    }

    public function test_delivery_deduplicates_by_recipient_channel_and_repeat_slot_across_config_versions(): void
    {
        [$req, $config, $ga, $signal] = $this->context();
        $delivery = $this->delivery($signal, $config, $ga->user_id);
        $this->assertSame(0, $delivery->repeat_slot);
        $this->assertSame($signal->id, $delivery->signal->id);
        $this->assertSame($ga->user_id, $delivery->recipient->id);
        $this->assertMysqlError([1062], fn () => $this->delivery($signal, $config, $ga->user_id));
        $next = $this->config($req->vehicleProfile, ['effective_from' => '2027-02-01', 'enabled' => true]);
        $this->ga($next, $ga->user_id);
        $this->assertMysqlError([1062], fn () => $this->delivery($signal, $next, $ga->user_id));
        $repeat = $this->delivery($signal, $next, $ga->user_id, ['repeat_slot' => 1, 'scheduled_for' => '2027-06-09']);
        $this->assertSame(1, $repeat->repeat_slot);
        $other = $this->ga($config, User::factory()->create()->id);
        $this->assertNotSame($delivery->id, $this->delivery($signal, $config, $other->user_id)->id);
    }

    public function test_delivery_requires_explicit_recipient_source_and_matching_company_and_stage(): void
    {
        [$req, $config, $ga, $signal] = $this->context('expiring_soon');
        $other = User::factory()->create()->id;
        $this->assertMysqlError([3819, 4025], fn () => $this->delivery($signal, $config, $ga->user_id, ['repeat_slot' => 1]));
        $this->assertMysqlError([3819, 4025], fn () => $this->delivery($signal, $config, $ga->user_id, ['channel' => 'email']));
        $this->assertMysqlError([3819, 4025], fn () => $this->delivery($signal, $config, $ga->user_id, ['ga_user_id' => null]));
        $this->assertMysqlError([1452], fn () => $this->delivery($signal, $config, $other));
        $this->assertMysqlError([1452], fn () => $this->delivery($signal, $config, $ga->user_id, ['stage' => 'expired']));
        $foreignConfig = $this->config($this->profile());
        $this->ga($foreignConfig, $ga->user_id);
        $this->assertMysqlError([1452], fn () => $this->delivery($signal, $foreignConfig, $ga->user_id));
        $pic = DB::table('maintenance_vehicle_pic_assignments')->insertGetId([
            'vehicle_profile_id' => $req->vehicle_profile_id, 'user_id' => $ga->user_id,
            'effective_from' => '2027-01-01', 'changed_by' => $ga->user_id, 'reason' => 'Synthetic PIC.',
        ]);
        $this->assertMysqlError([1452], fn () => $this->delivery($signal, $config, $other, ['ga_user_id' => null, 'pic_assignment_id' => $pic]));
        $delivery = $this->delivery($signal, $config, $ga->user_id, ['pic_assignment_id' => $pic]);
        $this->assertSame($pic, $delivery->picAssignment->id);
        $this->assertSame($ga->user_id, $delivery->ga_user_id);
        $this->assertMysqlError([1062], fn () => $this->delivery($signal, $config, $ga->user_id, ['ga_user_id' => null, 'pic_assignment_id' => $pic]));
    }

    public function test_blocked_signal_history_does_not_claim_delivery_and_is_unique_per_day(): void
    {
        [, , , $signal] = $this->context();
        $shape = ['event' => 'blocked_no_recipient', 'blocked_day' => '2027-06-02'];
        $event = $this->event($signal, null, $shape);
        $this->assertNull($event->delivery);
        $this->assertNull($event->notification_id);
        $this->assertCount(0, $signal->deliveries);
        $this->assertMysqlError([1062], fn () => $this->event($signal, null, $shape));
        $this->assertMysqlError([3819, 4025], fn () => $this->event($signal, null));
        $this->assertMysqlError([3819, 4025], fn () => $this->event($signal, null, $shape + ['notification_id' => (string) Str::uuid()]));
    }

    public function test_attempt_history_one_outcome_per_attempt_and_one_terminal_result(): void
    {
        [, $config, $ga, $signal] = $this->context();
        $delivery = $this->delivery($signal, $config, $ga->user_id);
        $this->event($signal, $delivery);
        $this->event($signal, $delivery, ['event' => 'attempt_started', 'attempt_no' => 1]);
        $this->event($signal, $delivery, ['event' => 'retryable_failure', 'attempt_no' => 1, 'outcome_slot' => 1]);
        $this->assertMysqlError([1062], fn () => $this->event($signal, $delivery, [
            'event' => 'failed', 'attempt_no' => 1, 'terminal_slot' => 1, 'outcome_slot' => 1,
        ]));
        $this->event($signal, $delivery, ['event' => 'attempt_started', 'attempt_no' => 2]);
        $sent = ['event' => 'sent', 'attempt_no' => 2, 'terminal_slot' => 1, 'outcome_slot' => 1];
        $this->assertMysqlError([3819, 4025], fn () => $this->event($signal, $delivery, $sent));
        $actual = $this->event($signal, $delivery, $sent + ['notification_id' => (string) Str::uuid()]);
        $this->assertMysqlError([1062], fn () => $this->event($signal, $delivery, [
            'event' => 'suppressed', 'attempt_no' => 3, 'terminal_slot' => 1, 'outcome_slot' => 1,
        ]));
        $this->assertSame($actual->id, $delivery->events()->firstOrFail()->id);
        $this->assertCount(5, $delivery->events()->get());
        // This is a schema fixture, not evidence of actual inbox delivery.
        $this->assertDatabaseMissing('notifications', ['id' => $actual->notification_id]);
    }

    public function test_event_cannot_reference_delivery_of_another_signal_and_failed_cannot_claim_notification(): void
    {
        [$req, $config, $ga, $signal] = $this->context();
        $delivery = $this->delivery($signal, $config, $ga->user_id);
        $other = $this->signal($req);
        $this->assertMysqlError([1452], fn () => $this->event($other, $delivery));
        $this->assertMysqlError([3819, 4025], fn () => $this->event($signal, $delivery, [
            'event' => 'failed', 'attempt_no' => 1, 'terminal_slot' => 1, 'outcome_slot' => 1,
            'notification_id' => (string) Str::uuid(),
        ]));
        $this->assertMysqlError([3819, 4025], fn () => $this->event($signal, $delivery, [
            'event' => 'sent', 'attempt_no' => 0, 'terminal_slot' => 1, 'outcome_slot' => 1,
            'notification_id' => (string) Str::uuid(),
        ]));
    }

    public function test_history_is_immutable_and_restrictive_and_rollback_refuses_data(): void
    {
        [, $config, $ga, $signal] = $this->context();
        $delivery = $this->delivery($signal, $config, $ga->user_id);
        $event = $this->event($signal, $delivery);
        foreach ([[$config, 'reason', 'Changed'], [$ga, 'user_id', 999999999],
            [$signal, 'stage', 'expires_today'], [$delivery, 'repeat_slot', 2], [$event, 'reason_code', 'changed']] as [$row, $field, $value]) {
            try {
                $row->forceFill([$field => $value])->save();
                $this->fail('Expected immutable update refusal.');
            } catch (\LogicException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            try {
                $row->delete();
                $this->fail('Expected immutable delete refusal.');
            } catch (\LogicException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_reminder_signals')->where('id', $signal->id)->delete());
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_reminder_deliveries')->where('id', $delivery->id)->delete());
        $this->assertMysqlError([1451], fn () => DB::table('maintenance_reminder_ga_recipients')->where('id', $ga->id)->delete());
        $migration = require database_path('migrations/2026_12_11_090011_create_maintenance_preventive_reminder_tables.php');
        try {
            $migration->down();
            $this->fail('Expected rollback refusal.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rollback ditolak', $exception->getMessage());
        }
        $this->assertSame('queued', $event->fresh()->event);
        $this->assertSame(0, $delivery->fresh()->repeat_slot);
    }
}
