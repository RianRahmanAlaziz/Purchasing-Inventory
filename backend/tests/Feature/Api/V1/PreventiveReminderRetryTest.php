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

final class PreventiveReminderRetryTest extends TestCase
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

    public function test_success_uses_same_atomic_delivery_and_terminal_replay(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $first = $this->attempt($delivery);
        $this->assertSame('sent', $first['status']);
        $this->assertSame([
            ['attempt_started', 1, null, null], ['sent', 1, 1, 1],
        ], $this->history($delivery));
        $this->assertSame($delivery->id, $this->inboxData($delivery)['delivery_id']);
        $this->assertSame(['status' => 'sent', 'replayed' => true, 'event_id' => $first['event_id']], $this->attempt($delivery));
        $this->assertCount(2, $this->history($delivery));
    }

    public function test_known_write_failure_rolls_back_inbox_and_persists_attempt_outcome(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $result = $this->failing(fn () => $this->attempt($delivery));
        $this->assertSame('retryable_failure', $result['status']);
        $this->assertSame('2027-02-10T09:01:00+00:00', $result['retry_at']);
        $this->assertSame([
            ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1],
        ], $this->history($delivery));
        $this->assertNoInbox($delivery);
        $event = MaintenanceReminderEvent::query()->findOrFail($result['event_id']);
        $this->assertSame('database_notification_write_failed', $event->reason_code);
        $this->assertNull($event->notification_id);
        $this->assertStringNotContainsString('Synthetic', $event->reason_code);
    }

    public function test_backoff_is_persistent_and_retry_succeeds_at_exact_boundary(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->failing(fn () => $this->attempt($delivery));
        $this->at('2027-02-10 09:00:59');
        $this->assertSame('backoff', $this->attempt($delivery)['status']);
        $this->assertCount(2, $this->history($delivery));
        $this->assertNoInbox($delivery);
        $this->at('2027-02-10 09:01:00');
        $result = $this->attempt($delivery);
        $this->assertSame('sent', $result['status']);
        $this->assertSame([
            ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1],
            ['attempt_started', 2, null, null], ['sent', 2, 1, 1],
        ], $this->history($delivery));
        $this->assertSame(1, DB::table('notifications')->where('id', PreventiveReminderNotification::id($delivery->id))->count());
        $this->assertTrue($this->attempt($delivery)['replayed']);
    }

    public function test_default_three_attempts_end_in_terminal_failure_without_inbox_or_repeat(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->failing(function () use ($delivery): void {
            $this->assertSame('retryable_failure', $this->attempt($delivery)['status']);
            $this->at('2027-02-10 09:01:00');
            $result = $this->attempt($delivery);
            $this->assertSame('retryable_failure', $result['status']);
            $this->assertSame('2027-02-10T09:06:00+00:00', $result['retry_at']);
            $this->at('2027-02-10 09:05:59');
            $this->assertSame('backoff', $this->attempt($delivery)['status']);
            $this->at('2027-02-10 09:06:00');
            $result = $this->attempt($delivery);
            $this->assertSame('failed', $result['status']);
            $this->assertArrayNotHasKey('retry_at', $result);
        });
        $this->assertSame([
            ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1],
            ['attempt_started', 2, null, null], ['retryable_failure', 2, null, 1],
            ['attempt_started', 3, null, null], ['failed', 3, 1, 1],
        ], $this->history($delivery));
        $this->assertNoInbox($delivery);
        $this->at('2027-03-01 09:00:00');
        $this->assertSame('failed', $this->attempt($delivery)['status']);
        $this->assertTrue($this->attempt($delivery)['replayed']);
        $this->assertCount(6, $this->history($delivery));
        $this->assertSame([], $this->collect($profile)['delivery_ids']);
    }

    public function test_original_config_pins_retry_limit_even_after_new_version(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        // Explicit synthetic effective configuration before creating intent.
        $limited = $this->config($profile, ['effective_from' => '2027-02-01', 'enabled' => true, 'max_attempts' => 1]);
        $this->ga($limited, $ga->id);
        $delivery = $this->pending($profile);
        $this->assertSame($limited->id, $delivery->config_version_id);
        $new = $this->config($profile, ['effective_from' => '2027-03-01', 'enabled' => true, 'max_attempts' => 10]);
        $this->ga($new, $ga->id);
        $this->at('2027-03-01 01:00:00');
        $this->assertSame('failed', $this->failing(fn () => $this->attempt($delivery))['status']);
        $this->assertSame([['attempt_started', 1, null, null], ['failed', 1, 1, 1]], $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_backoff_caps_at_900_seconds_and_higher_config_limit_is_respected(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $config = $this->config($profile, ['effective_from' => '2027-02-01', 'enabled' => true, 'max_attempts' => 5]);
        $this->ga($config, $ga->id);
        $delivery = $this->pending($profile);
        $this->failing(function () use ($delivery): void {
            foreach ([
                ['2027-02-10 09:00:00', '2027-02-10T09:01:00+00:00'],
                ['2027-02-10 09:01:00', '2027-02-10T09:06:00+00:00'],
                ['2027-02-10 09:06:00', '2027-02-10T09:21:00+00:00'],
                ['2027-02-10 09:21:00', '2027-02-10T09:36:00+00:00'],
            ] as [$at, $next]) {
                $this->at($at);
                $this->assertSame($next, $this->attempt($delivery)['retry_at']);
            }
        });
        $this->at('2027-02-10 09:36:00');
        $this->assertSame('sent', $this->attempt($delivery)['status']);
        $this->assertSame(['sent', 5, 1, 1], $this->history($delivery)[9]);
    }

    public function test_revalidation_after_failure_suppresses_revoked_recipient(): void
    {
        [$profile, , , , , $ga] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->failing(fn () => $this->attempt($delivery));
        $ga->revokePermissionTo('maintenance.preventive-reminders.receive');
        $this->at('2027-02-10 09:01:00');
        $this->assertSame('suppressed', $this->attempt($delivery)['status']);
        $this->assertSame([
            ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1], ['suppressed', 2, 1, 1],
        ], $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_disabled_switch_preserves_retry_ledger_and_does_not_consume_attempt(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->failing(fn () => $this->attempt($delivery));
        config(['maintenance.preventive_reminders.delivery_enabled' => false]);
        $this->at('2027-02-10 09:01:00');
        $this->assertSame('disabled', $this->attempt($delivery)['status']);
        $this->assertCount(2, $this->history($delivery));
        config(['maintenance.preventive_reminders.delivery_enabled' => true]);
        $this->assertSame('sent', $this->attempt($delivery)['status']);
        $this->assertSame(['sent', 2, 1, 1], $this->history($delivery)[3]);
    }

    public function test_unexpected_programming_error_rolls_back_entire_attempt_without_fabricated_failure(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $dispatcher = MaintenanceReminderEvent::getEventDispatcher();
        MaintenanceReminderEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event): void {
            if ($event->event === 'sent') {
                throw new \LogicException('Synthetic programming error.');
            }
        });
        try {
            try {
                $this->attempt($delivery);
                $this->fail('Expected error propagation.');
            } catch (\LogicException $exception) {
                $this->assertSame('Synthetic programming error.', $exception->getMessage());
            }
        } finally {
            MaintenanceReminderEvent::setEventDispatcher($dispatcher);
        }
        $this->assertNoInbox($delivery);
        $this->assertSame([], $this->history($delivery));
        $this->assertSame('sent', $this->attempt($delivery)['status']);
    }

    public function test_failure_audit_error_rolls_back_outer_transaction_and_inbox(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $dispatcher = MaintenanceReminderEvent::getEventDispatcher();
        MaintenanceReminderEvent::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderEvent::created(static function (MaintenanceReminderEvent $event): void {
            if (in_array($event->event, ['sent', 'retryable_failure'], true)) {
                throw new \RuntimeException('Synthetic audit failure.');
            }
        });
        try {
            try {
                $this->attempt($delivery);
                $this->fail('Expected audit error propagation.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic audit failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceReminderEvent::setEventDispatcher($dispatcher);
        }
        $this->assertSame([], $this->history($delivery));
        $this->assertNoInbox($delivery);
        $this->assertSame('sent', $this->attempt($delivery)['status']);
    }

    public function test_one_shot_path_cannot_bypass_retry_backoff_or_ledger(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->failing(fn () => $this->attempt($delivery));
        try {
            $this->send($delivery);
            $this->fail('Expected conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertStringContainsString('rekonsiliasi', $exception->getMessage());
        }
        $this->assertCount(2, $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_unfinished_attempt_fails_closed_instead_of_guessing_outcome(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => 'attempt_started', 'attempt_no' => 1, 'reason_code' => 'synthetic_unfinished',
            'created_at' => now(),
        ]);
        try {
            $this->attempt($delivery);
            $this->fail('Expected reconciliation conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertStringContainsString('rekonsiliasi', $exception->getMessage());
        }
        $this->assertCount(1, $this->history($delivery));
        $this->assertNoInbox($delivery);
    }

    public function test_queued_handoff_is_preserved_across_failure_and_success(): void
    {
        [$profile] = $this->fixture();
        $delivery = $this->pending($profile);
        $this->row(MaintenanceReminderEvent::class, [
            'signal_id' => $delivery->signal_id, 'delivery_id' => $delivery->id,
            'event' => 'queued', 'attempt_no' => 0, 'reason_code' => 'synthetic_queue_fixture', 'created_at' => now(),
        ]);
        $this->failing(fn () => $this->attempt($delivery));
        $this->at('2027-02-10 09:01:00');
        $this->assertSame('sent', $this->attempt($delivery)['status']);
        $this->assertSame([
            ['queued', 0, null, null], ['attempt_started', 1, null, null], ['retryable_failure', 1, null, 1],
            ['attempt_started', 2, null, null], ['sent', 2, 1, 1],
        ], $this->history($delivery));
    }
}
