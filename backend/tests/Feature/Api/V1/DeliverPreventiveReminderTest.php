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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DeliverPreventiveReminderTest extends TestCase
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

    private function assertSuppressed(MaintenanceReminderDelivery $delivery, string $reason): void
    {
        $result = $this->send($delivery);
        $this->assertSame('suppressed', $result['status']);
        $this->assertFalse($result['replayed']);
        $event = $delivery->events()->where('terminal_slot', 1)->sole();
        $this->assertSame('suppressed', $event->event);
        $this->assertSame($reason, $event->reason_code);
        $this->assertSame(0, $event->attempt_no);
        $this->assertNull($event->notification_id);
        $this->assertNoInbox($delivery);
        $again = $this->send($delivery);
        $this->assertTrue($again['replayed']);
        $this->assertSame($event->id, $again['event_id']);
        $this->assertCount(1, $delivery->events()->get());
    }

    public function test_global_switch_disabled_leaves_pending_intent_without_events_or_inbox(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        config(['maintenance.preventive_reminders.delivery_enabled' => false]);
        $this->assertSame(['status' => 'disabled', 'replayed' => false, 'event_id' => null], $this->send($delivery));
        $this->assertNoInbox($delivery);
        $this->assertCount(0, $delivery->events()->get());
        config(['maintenance.preventive_reminders.delivery_enabled' => true]);
        $this->assertSame('sent', $this->send($delivery)['status']);
    }

    public function test_actual_inbox_and_sent_event_are_created_once_without_purchasing_changes(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $delivery = $this->pending($profile);
        $before = DB::table('notifications')->where('type', PurchaseOrderNotification::TYPE)->get()->toArray();
        $result = $this->send($delivery);
        $this->assertSame('sent', $result['status']);
        $this->assertFalse($result['replayed']);
        $id = PreventiveReminderNotification::id($delivery->id);
        $row = DB::table('notifications')->where('id', $id)->sole();
        $this->assertSame(PreventiveReminderNotification::TYPE, $row->type);
        $this->assertSame($ga->getMorphClass(), $row->notifiable_type);
        $this->assertSame($ga->id, (int) $row->notifiable_id);
        $this->assertNull($row->read_at);
        $this->assertSame($delivery->id, $this->inboxData($delivery)['delivery_id']);
        $this->assertSame('expired', $this->inboxData($delivery)['stage']);
        $this->assertSame('kir', $this->inboxData($delivery)['document_type']);
        $this->assertSame('2027-02-01', $this->inboxData($delivery)['target_date']);
        $this->assertStringNotContainsString('TEST-001', $row->data);
        $this->assertStringNotContainsString('Synthetic holder', $row->data);
        $this->assertStringNotContainsString($delivery->signal->signal_key, $row->data);
        $this->assertArrayNotHasKey('details', $this->inboxData($delivery));
        $events = $delivery->events()->reorder('id')->get();
        $this->assertSame(['attempt_started', 'sent'], $events->pluck('event')->all());
        $this->assertSame($id, $events[1]->notification_id);
        $this->assertSame($result['event_id'], $events[1]->id);
        $this->assertSame(1, $events[1]->attempt_no);
        $this->assertSame(['status' => 'sent', 'replayed' => true, 'event_id' => $result['event_id']], $this->send($delivery));
        $this->assertCount(2, $delivery->events()->get());
        $this->assertSame(1, DB::table('notifications')->where('id', $id)->count());
        $this->assertEquals($before, DB::table('notifications')->where('type', PurchaseOrderNotification::TYPE)->get()->toArray());
    }

    public function test_terminal_replay_does_not_recreate_notification_after_inbox_retention(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $first = $this->send($delivery);
        DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))->delete();
        $this->assertSame(['status' => 'sent', 'replayed' => true, 'event_id' => $first['event_id']], $this->send($delivery));
        $this->assertNoInbox($delivery);
        $this->assertCount(2, $delivery->events()->get());
    }

    public function test_changed_stage_suppresses_old_intent_and_current_stage_can_send(): void
    {
        [$profile] = $this->fixture(['expires_on' => '2027-02-20']);
        $warning = $this->pending($profile);
        $this->assertSame('expiring_soon', $warning->stage);
        $this->at('2027-02-20 01:00:00');
        $this->assertSuppressed($warning, 'signal_not_current');
        $today = $this->pending($profile);
        $this->assertSame('expires_today', $today->stage);
        $this->assertSame('sent', $this->send($today)['status']);
    }

    public function test_effective_renewal_suppresses_expired_predecessor(): void
    {
        [$profile, $req, , $doc] = $this->fixture();
        $delivery = $this->pending($profile);
        $renewal = $this->document($req, [
            'change_kind' => 'renewal', 'previous_version_id' => $doc->id,
            'issued_on' => '2027-02-10', 'valid_from' => '2027-02-11', 'expires_on' => '2028-02-10',
            'created_at' => '2027-02-10 09:01:00',
        ]);
        $this->decision($renewal, ['decided_at' => '2027-02-10 09:02:00']);
        $this->at('2027-02-11 01:00:00');
        $this->assertSuppressed($delivery, 'signal_not_current');
    }

    public function test_revoked_permission_suppresses_recipient_without_creating_inbox(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $delivery = $this->pending($profile);
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $this->assertSuppressed($delivery, 'recipient_ineligible');
    }

    public function test_pic_removal_and_new_config_revalidate_existing_recipient_sources(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $pic = $this->recipient();
        $this->pic($profile, $pic);
        $this->collect($profile);
        $gaDelivery = MaintenanceReminderDelivery::query()->where('recipient_user_id', $ga->id)->sole();
        $picDelivery = MaintenanceReminderDelivery::query()->where('recipient_user_id', $pic->id)->sole();
        $newConfig = $this->config($profile, ['effective_from' => '2027-03-01', 'enabled' => true]);
        $this->ga($newConfig, $ga->id);
        $this->pic($profile, null, '2027-03-01');
        $this->at('2027-03-01 01:00:00');
        $this->assertSuppressed($picDelivery, 'recipient_ineligible');
        $this->assertNotSame($newConfig->id, $gaDelivery->config_version_id);
        $this->assertSame('sent', $this->send($gaDelivery)['status']);
        $this->assertSame('2027-03-01', $this->inboxData($gaDelivery)['as_of_date']);
    }

    public function test_disabled_effective_configuration_suppresses_old_intent(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->config($profile, ['effective_from' => '2027-03-01', 'enabled' => false]);
        $this->at('2027-03-01 01:00:00');
        $this->assertSuppressed($delivery, 'config_not_enabled');
    }

    public function test_inactive_asset_and_owner_change_suppress_old_intents(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        DB::table('maintenance_assets')->where('id', $profile->asset_id)->update(['is_active' => false]);
        $this->assertSuppressed($delivery, 'asset_ineligible');

        [$other] = $this->fixture();
        $otherDelivery = $this->pending($other);
        $company = Company::query()->create(['name' => 'PT Changed Owner '.Str::random(12)]);
        DB::table('maintenance_assets')->where('id', $other->asset_id)->update(['company_id' => $company->id]);
        $this->assertSuppressed($otherDelivery, 'owner_changed');
    }

    public function test_future_scheduled_intent_is_deferred_without_terminal_event(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        DB::table('maintenance_reminder_deliveries')->where('id', $delivery->id)->update(['scheduled_for' => '2027-02-11']);
        $this->assertSame('not_due', $this->send($delivery)['status']);
        $this->assertNoInbox($delivery);
        $this->assertCount(0, $delivery->events()->get());
        $this->at('2027-02-11 01:00:00');
        $this->assertSame('sent', $this->send($delivery)['status']);
    }

    public function test_sent_event_failure_rolls_back_inbox_and_attempt_then_can_retry(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $dispatcher = MaintenanceReminderEvent::getEventDispatcher();
        MaintenanceReminderEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event): void {
            if ($event->event === 'sent') {
                throw new \RuntimeException('Synthetic sent event failure.');
            }
        });
        try {
            try {
                $this->send($delivery);
                $this->fail('Expected transaction rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic sent event failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceReminderEvent::setEventDispatcher($dispatcher);
        }
        $this->assertNoInbox($delivery);
        $this->assertCount(0, $delivery->events()->get());
        $this->assertSame('sent', $this->send($delivery)['status']);
        $this->assertCount(2, $delivery->events()->get());
    }

    public function test_conflicting_notification_id_is_not_adopted_as_delivery_success(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $delivery = $this->pending($profile);
        $id = PreventiveReminderNotification::id($delivery->id);
        DB::table('notifications')->insert([
            'id' => $id, 'type' => PurchaseOrderNotification::TYPE,
            'notifiable_type' => $ga->getMorphClass(), 'notifiable_id' => $ga->id,
            'data' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $this->send($delivery);
            $this->fail('Expected collision conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertStringContainsString('Identitas notifikasi', $exception->getMessage());
        }
        $this->assertDatabaseHas('notifications', ['id' => $id, 'type' => PurchaseOrderNotification::TYPE, 'data' => '{}']);
        $this->assertCount(0, $delivery->events()->get());
    }

    public function test_existing_queue_event_is_preserved_and_unfinished_attempt_fails_closed(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => 'queued', 'attempt_no' => 0, 'reason_code' => 'synthetic_queue_fixture', 'created_at' => now(),
        ]);
        $this->assertSame('sent', $this->send($delivery)['status']);
        $this->assertSame(['queued', 'attempt_started', 'sent'], $delivery->events()->reorder('id')->pluck('event')->all());
        [$other] = $this->fixture();
        $unfinished = $this->pending($other);
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $unfinished->signal_id, 'delivery_id' => $unfinished->id,
            'event' => 'attempt_started', 'attempt_no' => 1, 'reason_code' => 'synthetic_unfinished', 'created_at' => now(),
        ]);
        try {
            $this->send($unfinished);
            $this->fail('Expected unresolved attempt conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertStringContainsString('rekonsiliasi', $exception->getMessage());
        }
        $this->assertNoInbox($unfinished);
        $this->assertCount(1, $unfinished->events()->get());
    }

    public function test_repeat_is_based_on_real_sent_event_and_has_distinct_notification_id(): void
    {
        [$profile] = $this->fixture();
        $first = $this->pending($profile);
        $this->assertSame('sent', $this->send($first)['status']);
        $this->at('2027-02-16 09:00:00');
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
        $this->at('2027-02-17 01:00:00');
        $repeat = $this->pending($profile);
        $this->assertSame(1, $repeat->repeat_slot);
        $this->assertSame('sent', $this->send($repeat)['status']);
        $this->assertNotSame(PreventiveReminderNotification::id($first->id), PreventiveReminderNotification::id($repeat->id));
        $this->assertSame(1, $this->inboxData($repeat)['repeat_slot']);
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
    }

    public function test_independent_periodic_check_can_deliver_without_approved_document(): void
    {
        [$profile, $req, $rule] = $this->fixture(approve: false);
        $check = $this->check($req, $rule);
        $this->checkDecision($check);
        $this->at('2027-08-01 09:00:00');
        $delivery = $this->pending($profile);
        $this->assertSame('document_check', $delivery->signal->kind);
        $this->assertSame('sent', $this->send($delivery)['status']);
        $this->assertSame('document_check', $this->inboxData($delivery)['kind']);
        $this->assertSame('overdue', $this->inboxData($delivery)['stage']);
    }

    public function test_service_cycle_delivery_uses_current_verified_service_resolver(): void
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
        $delivery = $signal->deliveries()->sole();
        $this->assertSame('sent', $this->send($delivery)['status']);
        $this->assertSame('service', $this->inboxData($delivery)['kind']);
        $this->assertSame('overdue', $this->inboxData($delivery)['stage']);
    }

}
