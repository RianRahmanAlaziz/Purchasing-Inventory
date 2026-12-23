<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\CollectPreventiveReminderIntents;
use App\Domain\Maintenance\Actions\DeliverPreventiveReminder;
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
use Laravel\Sanctum\Sanctum;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MaintenanceNotificationInboxTest extends TestCase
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

    private const URL = '/api/v1/maintenance/notifications';
    private const PO_URL = '/api/v1/notifications';

    private function login(User $user): void
    {
        Sanctum::actingAs($user->fresh(), ['*']);
    }

    private function sentFixture(): array
    {
        [$profile, , , , , $ga] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->assertSame('sent', $this->send($delivery)['status']);

        return [$profile, $ga, $delivery, PreventiveReminderNotification::id($delivery->id)];
    }

    private function repeat(MaintenanceVehicleProfile $profile): string
    {
        $this->at('2027-02-17 01:00:00');
        $delivery = $this->pending($profile);
        $this->assertSame(1, $delivery->repeat_slot);
        $this->assertSame('sent', $this->send($delivery)['status']);

        return PreventiveReminderNotification::id($delivery->id);
    }

    private function fakeNotification(User $user, string $type = PurchaseOrderNotification::TYPE): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => $type, 'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id, 'data' => json_encode(['title' => 'Synthetic notification'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_all_inbox_routes_require_authentication(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL.'/read-all')->assertUnauthorized();
        $this->patchJson(self::URL.'/'.Str::uuid().'/read')->assertUnauthorized();
    }

    public function test_receive_permission_and_current_global_scope_are_required(): void
    {
        [, $ga, , $id] = $this->sentFixture();
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $ga->givePermissionTo('maintenance.preventive-reminders.history.view');
        $this->login($ga);
        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL.'/'.$id.'/read')->assertForbidden();
        $this->patchJson(self::URL.'/read-all')->assertForbidden();
        $ga->givePermissionTo('maintenance.preventive-reminders.receive');
        $ga->revokePermissionTo('maintenance.vehicles.view-all-companies');
        $this->login($ga);
        $this->getJson(self::URL)->assertForbidden();
        $ga->givePermissionTo('maintenance.vehicles.view-all-companies');
        $ga->revokePermissionTo('maintenance.documents.view');
        $this->login($ga);
        $this->getJson(self::URL)->assertForbidden();
        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
    }

    public function test_inactive_account_or_no_eligible_role_is_forbidden(): void
    {
        [, $ga, , $id] = $this->sentFixture();
        $ga->syncRoles([]);
        $this->login($ga);
        $this->getJson(self::URL)->assertForbidden();
        $ga->assignRole(Role::findOrCreate('inbox_restore_'.Str::random(12), 'web'));
        $ga->forceFill(['is_active' => false])->save();
        $this->login($ga);
        $this->patchJson(self::URL.'/'.$id.'/read')->assertForbidden();
        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
    }

    public function test_personal_inbox_lists_actual_sent_row_without_history_permission_or_mutation(): void
    {
        [, $ga, $delivery, $id] = $this->sentFixture();
        $this->sentFixture();
        $this->fakeNotification($ga);
        $this->login($ga);
        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('meta.scope', 'own_recipient_history')
            ->assertJsonPath('data.notifications.0.id', $id)
            ->assertJsonPath('data.notifications.0.delivery_id', $delivery->id)
            ->assertJsonPath('data.notifications.0.signal_id', $delivery->signal_id)
            ->assertJsonPath('data.notifications.0.stage', 'expired')
            ->assertJsonPath('data.notifications.0.document_type', 'kir')
            ->assertJsonPath('data.notifications.0.target_date', '2027-02-01')
            ->assertJsonPath('data.notifications.0.read_at', null)
            ->assertJsonMissingPath('data.notifications.0.signal_key')
            ->assertJsonMissingPath('data.notifications.0.details');
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
        $this->assertCount(2, $delivery->events()->get());
    }

    public function test_foreign_uuid_and_purchasing_uuid_are_not_accessible(): void
    {
        [, $ga, , $own] = $this->sentFixture();
        [, $other, , $foreign] = $this->sentFixture();
        $po = $this->fakeNotification($ga);
        $this->login($ga);
        $this->patchJson(self::URL.'/'.$foreign.'/read')->assertNotFound();
        $this->patchJson(self::URL.'/'.$po.'/read')->assertNotFound();
        $this->patchJson(self::URL.'/'.Str::uuid().'/read')->assertNotFound();
        $this->login($other);
        $this->patchJson(self::URL.'/'.$own.'/read')->assertNotFound();
        foreach ([$own, $foreign, $po] as $id) {
            $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
        }
    }

    public function test_mark_read_is_idempotent_and_preserves_original_read_timestamp(): void
    {
        [, $ga, $delivery, $id] = $this->sentFixture();
        $this->login($ga);
        $readAt = $this->patchJson(self::URL.'/'.$id.'/read')->assertOk()->assertJsonPath('data.id', $id)->json('data.read_at');
        $this->assertSame('2027-02-10T09:00:00+00:00', $readAt);
        $this->at('2027-02-11 01:00:00');
        $this->patchJson(self::URL.'/'.$id.'/read')->assertOk()->assertJsonPath('data.read_at', $readAt);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.unread_count', 0)
            ->assertJsonPath('data.notifications.0.read_at', $readAt);
        $this->assertCount(2, $delivery->events()->get());
        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => '2027-02-10 09:00:00']);
    }

    public function test_mark_all_read_only_changes_owned_maintenance_sent_rows(): void
    {
        [$profile, $ga, , $first] = $this->sentFixture();
        $second = $this->repeat($profile);
        [, , , $foreign] = $this->sentFixture();
        $po = $this->fakeNotification($ga);
        $orphan = $this->fakeNotification($ga, PreventiveReminderNotification::TYPE);
        $this->login($ga);
        $this->patchJson(self::URL.'/read-all')->assertOk()->assertJsonPath('data.updated_count', 2);
        $this->patchJson(self::URL.'/read-all')->assertOk()->assertJsonPath('data.updated_count', 0);
        foreach ([$first, $second] as $id) {
            $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => '2027-02-17 01:00:00']);
        }
        foreach ([$foreign, $po, $orphan] as $id) {
            $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
        }
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.unread_count', 0);
    }

    public function test_unread_filter_and_pagination_use_stable_order_and_exact_counts(): void
    {
        [$profile, $ga, , $first] = $this->sentFixture();
        $second = $this->repeat($profile);
        $this->login($ga);
        $this->getJson(self::URL.'?per_page=1')->assertOk()->assertJsonPath('data.unread_count', 2)
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonPath('data.notifications.0.id', $second);
        $this->getJson(self::URL.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.notifications.0.id', $first);
        $this->patchJson(self::URL.'/'.$second.'/read')->assertOk();
        $this->getJson(self::URL.'?unread_only=1&per_page=1')->assertOk()
            ->assertJsonPath('data.unread_count', 1)->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.notifications.0.id', $first);
        $this->getJson(self::URL.'?unread_only=0')->assertOk()->assertJsonPath('meta.pagination.total', 2);
    }

    public function test_orphan_or_wrong_recipient_notification_cannot_enter_inbox(): void
    {
        [, $ga, , $id] = $this->sentFixture();
        $other = $this->recipient();
        $orphan = $this->fakeNotification($ga, PreventiveReminderNotification::TYPE);
        DB::table('notifications')->where('id', $id)->update(['notifiable_id' => $other->id]);
        foreach ([$ga, $other] as $user) {
            $this->login($user);
            $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.pagination.total', 0);
            $this->patchJson(self::URL.'/'.$id.'/read')->assertNotFound();
            $this->patchJson(self::URL.'/'.$orphan.'/read')->assertNotFound();
            $this->patchJson(self::URL.'/read-all')->assertOk()->assertJsonPath('data.updated_count', 0);
        }
    }

    public function test_stored_json_is_not_a_source_of_authority_or_unfiltered_text(): void
    {
        [, $ga, $delivery, $id] = $this->sentFixture();
        DB::table('notifications')->where('id', $id)->update(['data' => json_encode([
            'delivery_id' => 999, 'owner_company_id' => 999, 'title' => 'SECRET', 'message' => 'SECRET',
            'target_date' => '2027-02-30', 'as_of_date' => ['SECRET'], 'document_type' => 'SECRET',
            'storage_key' => 'SECRET', 'recipient_user_id' => 999,
        ], JSON_THROW_ON_ERROR)]);
        $this->login($ga);
        $response = $this->getJson(self::URL)->assertOk()->assertJsonPath('data.notifications.0.delivery_id', $delivery->id)
            ->assertJsonPath('data.notifications.0.owner_company_id', $delivery->owner_company_id)
            ->assertJsonPath('data.notifications.0.title', 'Pengingat masa berlaku dokumen')
            ->assertJsonPath('data.notifications.0.target_date', null)
            ->assertJsonPath('data.notifications.0.document_type', null)
            ->assertJsonPath('data.notifications.0.as_of_date', null)
            ->assertJsonMissingPath('data.notifications.0.storage_key');
        $this->assertStringNotContainsString('SECRET', $response->getContent());
    }

    public function test_purchasing_inbox_remains_separate_in_both_directions(): void
    {
        [, $ga, , $id] = $this->sentFixture();
        $po = $this->fakeNotification($ga);
        $this->login($ga);
        $this->getJson(self::PO_URL)->assertOk()->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.notifications.0.id', $po)->assertJsonCount(1, 'data.notifications');
        $this->patchJson(self::PO_URL.'/'.$id.'/read')->assertNotFound();
        $this->patchJson(self::PO_URL.'/read-all')->assertOk();
        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.unread_count', 1)->assertJsonCount(1, 'data.notifications');
    }

    public function test_historical_inbox_remains_readable_when_delivery_disabled_but_rejects_extra_input(): void
    {
        [$profile, $ga, , $id] = $this->sentFixture();
        config(['maintenance.preventive_reminders.delivery_enabled' => false]);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['is_active' => false]);
        $this->login($ga);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.notifications.0.id', $id);
        foreach (['?recipient_user_id=1', '?per_page=101', '?page=0', '?unread_only=yes'] as $query) {
            $this->getJson(self::URL.$query)->assertUnprocessable();
        }
        $this->patchJson(self::URL.'/'.$id.'/read', ['read_at' => '2020-01-01'])->assertUnprocessable();
        $this->patchJson(self::URL.'/read-all?recipient_user_id=1')->assertUnprocessable();
        $this->postJson(self::URL, [])->assertStatus(405);
        $this->deleteJson(self::URL.'/'.$id.'/read')->assertStatus(405);
        $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
        $this->patchJson(self::URL.'/'.$id.'/read')->assertOk();
    }
}
