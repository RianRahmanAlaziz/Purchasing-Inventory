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
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenancePreventiveReminderApiTest extends TestCase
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

    private const URL = '/api/v1/maintenance';
    private const HISTORY = 'maintenance.preventive-reminders.history.view';
    private const CONFIG = 'maintenance.preventive-reminders.config.view';

    private function signIn(User $user): void
    {
        Sanctum::actingAs($user->fresh(), ['*']);
    }

    private function reader(): User
    {
        $user = $this->recipient();
        $user->revokePermissionTo('maintenance.preventive-reminders.receive');
        $user->givePermissionTo(self::HISTORY);

        return $user;
    }

    private function manager(): User
    {
        $user = $this->recipient();
        $user->revokePermissionTo('maintenance.preventive-reminders.receive');
        $user->givePermissionTo([self::CONFIG, 'maintenance.preventive-reminders.config.manage',
            'maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies']);

        return $user;
    }

    private function configPath(MaintenanceVehicleProfile $profile, string $suffix = ''): string
    {
        return self::URL.'/companies/'.$profile->asset->company_id.'/preventive-reminder-configs'.$suffix;
    }

    private function payload(int $recipient, array $changes = []): array
    {
        return array_replace(['effective_from' => '2027-03-01', 'enabled' => true, 'max_attempts' => 3,
            'ga_user_ids' => [$recipient], 'reason' => 'Synthetic HTTP configuration publication.'], $changes);
    }

    private function signals(string $suffix = ''): string
    {
        return self::URL.'/preventive-reminder-signals'.$suffix;
    }

    private function deliveries(string $suffix = ''): string
    {
        return self::URL.'/preventive-reminder-deliveries'.$suffix;
    }

    public function test_history_permission_registered_without_automatic_grants(): void
    {
        $this->assertTrue(Permission::query()->where('name', self::HISTORY)->where('guard_name', 'web')->exists());
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_11_090013_register_maintenance_preventive_reminder_history_permission.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_all_routes_require_authentication(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $result = $this->collect($profile);
        $signal = $result['signal_ids'][0];
        $delivery = $result['delivery_ids'][0];
        foreach ([$this->configPath($profile), $this->configPath($profile, '/effective'),
            $this->signals(), $this->signals('/'.$signal), $this->signals('/'.$signal.'/events'),
            $this->deliveries(), $this->deliveries('/'.$delivery), $this->deliveries('/'.$delivery.'/events')] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
        $this->postJson($this->configPath($profile), $this->payload($ga->id))->assertUnauthorized();
    }

    public function test_config_view_manage_receive_and_history_are_separate(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $this->signIn($ga);
        $this->getJson($this->configPath($profile))->assertForbidden();
        $this->getJson($this->signals())->assertForbidden();
        $this->getJson($this->deliveries())->assertForbidden();
        $reader = $this->reader();
        $this->signIn($reader);
        $this->getJson($this->signals())->assertOk();
        $this->getJson($this->configPath($profile))->assertForbidden();
        $this->postJson($this->configPath($profile), $this->payload($ga->id))->assertForbidden();
        $reader->givePermissionTo(self::CONFIG);
        $this->signIn($reader);
        $this->getJson($this->configPath($profile))->assertOk();
        $this->postJson($this->configPath($profile), $this->payload($ga->id))->assertForbidden();
        $this->signIn($this->manager());
        $this->getJson($this->configPath($profile))->assertOk();
        $this->getJson($this->signals())->assertForbidden();
    }

    public function test_history_requires_current_global_scope_and_active_eligible_account(): void
    {
        $reader = $this->reader();
        $reader->revokePermissionTo('maintenance.vehicles.view-all-companies');
        $this->signIn($reader);
        $this->getJson($this->signals())->assertForbidden();
        $reader->givePermissionTo('maintenance.vehicles.view-all-companies');
        $reader->revokePermissionTo('maintenance.documents.view');
        $this->signIn($reader);
        $this->getJson($this->deliveries())->assertForbidden();
        $reader->givePermissionTo('maintenance.documents.view');
        $reader->syncRoles([]);
        $this->signIn($reader);
        $this->getJson($this->signals())->assertForbidden();
        $inactive = $this->reader();
        DB::table('users')->where('id', $inactive->id)->update(['is_active' => false]);
        $this->signIn($inactive);
        $this->getJson($this->deliveries())->assertForbidden();
    }

    public function test_publish_configuration_replay_conflict_and_no_dispatch(): void
    {
        $profile = $this->profile();
        $ga = $this->recipient();
        $manager = $this->manager();
        $this->signIn($manager);
        $before = DB::table('notifications')->count();
        $path = $this->configPath($profile);
        $payload = $this->payload($ga->id);
        $id = $this->postJson($path, $payload)->assertCreated()->assertJsonPath('meta.replayed', false)
            ->assertJsonPath('data.ga_user_ids.0', $ga->id)->assertJsonPath('data.published_by', $manager->id)
            ->assertJsonPath('data.channel', 'in_app')->assertJsonPath('data.scan_time', '08:00')->json('data.id');
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('meta.replayed', true);
        $this->postJson($path, array_replace($payload, ['max_attempts' => 4]))->assertConflict();
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 1);
        $this->assertDatabaseCount('maintenance_reminder_signals', 0);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 0);
        $this->assertDatabaseCount('maintenance_reminder_events', 0);
        $this->assertSame($before, DB::table('notifications')->count());
    }

    public function test_strict_publication_validation_and_no_edit_delete_or_dispatch_routes(): void
    {
        $profile = $this->profile();
        $this->signIn($this->manager());
        $ga = $this->recipient();
        $path = $this->configPath($profile);
        $payload = $this->payload($ga->id);
        foreach (['channel' => 'email', 'company_id' => 1, 'repeat_days' => 1, 'published_by' => 1] as $field => $value) {
            $this->postJson($path, $payload + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->postJson($path.'?max_attempts=4', $payload)->assertUnprocessable()->assertJsonValidationErrors('query');
        $this->postJson($path, array_replace($payload, ['ga_user_ids' => []]))->assertUnprocessable()->assertJsonValidationErrors('ga_user_ids');
        $this->postJson($path, array_replace($payload, ['effective_from' => '2027-02-10']))->assertConflict();
        $this->postJson($path, array_replace($payload, ['ga_user_ids' => [999999999]]))->assertUnprocessable();
        $this->patchJson($path, ['enabled' => false])->assertStatus(405);
        $this->deleteJson($path)->assertStatus(405);
        $this->postJson($this->signals(), [])->assertStatus(405);
        $this->postJson($this->deliveries(), [])->assertStatus(405);
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
    }

    public function test_effective_config_and_history_pagination_are_company_specific(): void
    {
        [$profile, , , , $first, $ga] = $this->fixture();
        $other = $this->profile();
        $this->config($other);
        $this->signIn($this->manager());
        $path = $this->configPath($profile);
        $next = $this->postJson($path, $this->payload($ga->id, ['enabled' => false, 'ga_user_ids' => []]))
            ->assertCreated()->json('data.id');
        $this->getJson($path.'?per_page=1')->assertOk()->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.id', $next)->assertJsonPath('meta.pagination.last_page', 2);
        $this->getJson($path.'?enabled=1')->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $first->id);
        $this->at('2027-02-28 16:59:59');
        $this->getJson($path.'/effective')->assertOk()->assertJsonPath('data.status', 'enabled')->assertJsonPath('data.version.id', $first->id);
        $this->at('2027-02-28 17:00:00');
        $this->getJson($path.'/effective')->assertOk()->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.version.id', $next);
        $empty = $this->profile();
        $this->getJson($this->configPath($empty, '/effective'))->assertOk()->assertJsonPath('data.status', 'missing')->assertJsonPath('data.version', null);
        $this->getJson($path.'/effective?as_of=2027-01-01')->assertUnprocessable();
    }

    public function test_signal_history_is_scoped_paginated_and_does_not_expose_internal_details(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $result = $this->collect($profile);
        $id = $result['signal_ids'][0];
        $ga->givePermissionTo('maintenance.preventive-reminders.receive');
        $this->collect($profile);
        [$other] = $this->fixture();
        $this->collect($other);
        $this->signIn($this->reader());
        $response = $this->getJson($this->signals('?owner_company_id='.$profile->asset->company_id.'&kind=document_expiry&stage=expired&has_blocked_history=1&per_page=1'))
            ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.deliveries_count', 1)->assertJsonPath('data.0.blocked_events_count', 1)
            ->assertJsonMissingPath('data.0.signal_key')->assertJsonMissingPath('data.0.details');
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->getJson($this->signals('?has_blocked_history=0'))->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson($this->signals('/'.$id))->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('meta.evaluation_basis', 'recorded_history_not_current_eligibility')
            ->assertJsonMissingPath('data.details')->assertJsonMissingPath('data.signal_key');
        $this->getJson($this->signals('/'.$id.'/events?event=blocked_no_recipient'))->assertOk()
            ->assertJsonPath('data.0.delivery_id', null)->assertJsonPath('data.0.blocked_day', '2027-02-10');
    }

    public function test_delivery_status_is_ledger_derived_and_filtered_before_pagination(): void
    {
        [$profile, , , , $config, $ga] = $this->fixture();
        $pic = $this->recipient();
        $this->pic($profile, $pic);
        $result = $this->collect($profile);
        $first = MaintenanceReminderDelivery::query()->where('recipient_user_id', $ga->id)->sole();
        $second = MaintenanceReminderDelivery::query()->where('recipient_user_id', $pic->id)->sole();
        $this->terminal($first);
        $this->signIn($this->reader());
        $this->getJson($this->deliveries('?status=pending&per_page=1'))->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.0.status', 'pending');
        $this->getJson($this->deliveries('?status=sent&kind=document_expiry&owner_company_id='.$profile->asset->company_id.'&per_page=1'))
            ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $first->id)->assertJsonPath('data.0.status', 'sent');
        $this->getJson($this->deliveries('?signal_id='.$result['signal_ids'][0].'&recipient_user_id='.$ga->id.'&repeat_slot=0'))
            ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.config_version_id', $config->id);
        $this->getJson($this->deliveries('/'.$first->id))->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonMissingPath('data.signal');
        $this->getJson($this->deliveries('/'.$second->id.'/events'))->assertOk()->assertJsonPath('meta.pagination.total', 0);
    }

    public function test_event_filters_and_terminal_result_precedence(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->terminal($delivery, 'failed');
        // Inconsistent imported event after terminal must not mask terminal outcome.
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id, 'event' => 'attempt_started',
            'attempt_no' => 2, 'reason_code' => 'synthetic_inconsistent_history', 'created_at' => '2027-02-10 10:00:00',
        ]);
        $this->signIn($this->reader());
        $this->getJson($this->deliveries('?status=failed'))->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson($this->deliveries('?status=attempt_started'))->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson($this->deliveries('/'.$delivery->id.'/events?event=attempt_started&per_page=1&page=2'))
            ->assertOk()->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.attempt_no', 1)
            ->assertJsonMissingPath('data.0.notification_id')->assertJsonMissingPath('data.0.outcome_slot');
        $this->getJson($this->signals('/'.$delivery->signal_id.'/events'))->assertOk()->assertJsonPath('meta.pagination.total', 4);
    }

    public function test_nonterminal_status_and_retry_history_remain_distinct_from_pending(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->delivery($this->collect($profile)['delivery_ids'][0]);
        $this->signIn($this->reader());
        foreach ([['queued', 0, null], ['attempt_started', 1, null], ['retryable_failure', 1, 1]] as [$event, $attempt, $outcome]) {
            $this->row(MaintenanceReminderEvent::class, [
                'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
                'event' => $event, 'attempt_no' => $attempt, 'outcome_slot' => $outcome,
                'reason_code' => 'synthetic_ledger_fixture', 'created_at' => '2027-02-10 09:00:00',
            ]);
            $this->getJson($this->deliveries('/'.$delivery->id))->assertOk()->assertJsonPath('data.status', $event);
            $this->getJson($this->deliveries('?status='.$event))->assertOk()->assertJsonPath('meta.pagination.total', 1);
            $this->getJson($this->deliveries('?status=pending'))->assertOk()->assertJsonPath('meta.pagination.total', 0);
        }
    }

    public function test_strict_filters_missing_records_and_read_only_history(): void
    {
        [$profile] = $this->fixture();
        $result = $this->collect($profile);
        $signal = $result['signal_ids'][0];
        $delivery = $result['delivery_ids'][0];
        $this->signIn($this->reader());
        foreach ([$this->signals('?kind=unknown'), $this->signals('?has_blocked_history=yes'),
            $this->signals('?per_page=101'), $this->deliveries('?status=unknown'),
            $this->deliveries('?repeat_slot=-1'), $this->deliveries('?page=0'),
            $this->deliveries('?extra=1'), $this->signals('/'.$signal.'?as_of=2027-01-01'),
            $this->deliveries('/'.$delivery.'/events?event=unknown')] as $path) {
            $this->getJson($path)->assertUnprocessable();
        }
        $this->getJson($this->signals('/999999999'))->assertNotFound();
        $this->getJson($this->deliveries('/999999999/events'))->assertNotFound();
        $this->patchJson($this->deliveries('/'.$delivery), ['status' => 'sent'])->assertStatus(405);
        $this->deleteJson($this->signals('/'.$signal))->assertStatus(405);
        $this->assertDatabaseCount('maintenance_reminder_signals', 1);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 1);
        $this->assertDatabaseCount('maintenance_reminder_events', 0);
    }
}
