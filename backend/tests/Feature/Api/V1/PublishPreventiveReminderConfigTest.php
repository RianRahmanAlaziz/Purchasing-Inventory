<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Actions\PublishPreventiveReminderConfig;
use App\Domain\Maintenance\Exceptions\PreventiveReminderConflict;
use App\Domain\Maintenance\Models\MaintenanceReminderConfigVersion;
use App\Domain\Maintenance\Models\MaintenanceReminderGaRecipient;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolvePreventiveReminderConfig;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

final class PublishPreventiveReminderConfigTest extends TestCase
{
    use DatabaseTransactions;

    private const VIEW = ['maintenance.vehicles.view', 'maintenance.vehicles.view-all-companies'];
    private const MANAGE = ['maintenance.vehicles.manage', 'maintenance.vehicles.manage-all-companies',
        'maintenance.preventive-reminders.config.view', 'maintenance.preventive-reminders.config.manage'];
    private const RECEIVE = ['maintenance.meters.view', 'maintenance.plans.view', 'maintenance.documents.view',
        'maintenance.preventive-reminders.receive'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame('purchasing_test', DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00:00', 'UTC'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function company(): Company
    {
        return Company::query()->create(['name' => 'PT Reminder '.Str::random(12)]);
    }

    private function user(array $permissions, bool $role = true, bool $active = true): User
    {
        $user = User::factory()->create(['is_active' => $active]);
        if ($role) {
            $user->assignRole(Role::findOrCreate('rem_cfg_'.Str::lower(Str::random(12)), 'web'));
        $this->maintenanceAllCompaniesFixture($user);
        }
        $user->givePermissionTo(array_merge(self::VIEW, $permissions));

        return $user;
    }

    private function publisher(): User
    {
        return $this->user(self::MANAGE);
    }

    private function recipient(): User
    {
        return $this->user(self::RECEIVE);
    }

    private function data(array $ids = [], array $changes = []): array
    {
        return array_replace([
            'effective_from' => '2027-03-01', 'enabled' => true, 'max_attempts' => 3,
            'ga_user_ids' => $ids, 'reason' => 'Synthetic prospective reminder configuration.',
        ], $changes);
    }

    private function publish(Company $company, User $actor, array $data): array
    {
        return app(PublishPreventiveReminderConfig::class)->publish($company->id, $data, $actor);
    }

    private function resolve(Company $company, string $at): array
    {
        return app(ResolvePreventiveReminderConfig::class)->resolve($company->id, CarbonImmutable::parse($at, 'UTC'));
    }

    private function invalid(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    private function forbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function conflict(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected publication conflict.');
        } catch (PreventiveReminderConflict $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    public function test_permission_definitions_registered_without_automatic_grants(): void
    {
        foreach (['maintenance.preventive-reminders.config.view', 'maintenance.preventive-reminders.config.manage',
            'maintenance.preventive-reminders.receive'] as $permission) {
            $this->assertTrue(Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists());
        }
        $before = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_11_090012_register_maintenance_preventive_reminder_permissions.php');
        $migration->up();
        $this->assertEquals($before, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_publication_atomically_records_configuration_and_explicit_ga_without_dispatch(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $one = $this->recipient();
        $two = $this->recipient();
        $before = DB::table('notifications')->count();
        $result = $this->publish($company, $actor, $this->data([$two->id, $one->id]));
        $row = $result['row'];
        $this->assertFalse($result['replayed']);
        $this->assertSame($company->id, $row->company_id);
        $this->assertSame($actor->id, $row->published_by);
        $this->assertSame('2027-02-10 09:00:00', $row->published_at->utc()->toDateTimeString());
        $this->assertSame('in_app', $row->channel);
        $this->assertSame('Asia/Jakarta', $row->timezone);
        $this->assertSame('08:00', $row->scan_time);
        $this->assertSame(7, $row->repeat_days);
        $this->assertEqualsCanonicalizing([$one->id, $two->id], $row->gaRecipients->pluck('user_id')->all());
        $this->assertSame('missing', $this->resolve($company, '2027-02-28 16:59:59')['status']);
        $this->assertSame($row->id, $this->resolve($company, '2027-02-28 17:00:00')['version']->id);
        $this->assertSame('enabled', $this->resolve($company, '2027-02-28 17:00:00')['status']);
        $this->assertDatabaseCount('maintenance_reminder_signals', 0);
        $this->assertDatabaseCount('maintenance_reminder_deliveries', 0);
        $this->assertDatabaseCount('maintenance_reminder_events', 0);
        $this->assertSame($before, DB::table('notifications')->count());
    }

    public function test_publication_replay_normalizes_recipient_order_and_survives_effective_date(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $one = $this->recipient();
        $two = $this->recipient();
        $data = $this->data([$one->id, $two->id]);
        $first = $this->publish($company, $actor, $data)['row'];
        $this->travelTo(CarbonImmutable::parse('2027-03-02 09:00:00', 'UTC'));
        $again = $this->publish($company, $actor, array_replace($data, [
            'ga_user_ids' => [(string) $two->id, (string) $one->id], 'max_attempts' => '3',
            'enabled' => '1', 'reason' => '  '.$data['reason'].'  ',
        ]));
        $this->assertTrue($again['replayed']);
        $this->assertSame($first->id, $again['row']->id);
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 1);
        $this->assertDatabaseCount('maintenance_reminder_ga_recipients', 2);
    }

    public function test_conflicting_same_date_cannot_change_configuration_or_publisher(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $one = $this->recipient();
        $data = $this->data([$one->id]);
        $this->publish($company, $actor, $data);
        foreach ([['max_attempts' => 4], ['enabled' => false], ['reason' => 'Different publication reason.'],
            ['ga_user_ids' => [$this->recipient()->id]]] as $changes) {
            $this->conflict(fn () => $this->publish($company, $actor, array_replace($data, $changes)));
        }
        $this->conflict(fn () => $this->publish($company, $this->publisher(), $data));
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 1);
        $this->assertDatabaseCount('maintenance_reminder_ga_recipients', 1);
    }

    public function test_config_is_append_only_prospective_and_company_specific(): void
    {
        $company = $this->company();
        $other = $this->company();
        $actor = $this->publisher();
        $data = $this->data([$this->recipient()->id]);
        $first = $this->publish($company, $actor, $data)['row'];
        $this->conflict(fn () => $this->publish($company, $actor, array_replace($data, ['effective_from' => '2027-02-28'])));
        $this->conflict(fn () => $this->publish($other, $actor, array_replace($data, ['effective_from' => '2027-02-10'])));
        $second = $this->publish($company, $actor, $this->data([], [
            'effective_from' => '2027-04-01', 'enabled' => false,
        ]))['row'];
        $this->assertTrue($first->fresh()->enabled);
        $this->assertCount(1, $first->gaRecipients);
        $this->assertCount(0, $second->gaRecipients);
        $this->assertSame('enabled', $this->resolve($company, '2027-03-31 16:59:59')['status']);
        $this->assertSame('disabled', $this->resolve($company, '2027-03-31 17:00:00')['status']);
        $this->assertSame($second->id, $this->resolve($company, '2027-03-31 17:00:00')['version']->id);
        $this->assertSame('missing', $this->resolve($other, '2027-04-01 09:00:00')['status']);
        $this->assertFalse($this->publish($other, $actor, $data)['replayed']);
    }

    public function test_publication_rejects_invalid_payload_and_fixed_policy_overrides(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $id = $this->recipient()->id;
        foreach ([
            'channel' => 'email', 'scan_time' => '09:00', 'timezone' => 'UTC', 'repeat_days' => 1,
            'published_by' => $id, 'company_id' => $company->id, 'max_attempts' => 11,
            'effective_from' => '2027-02-30', 'reason' => '   ',
        ] as $field => $value) {
            $this->invalid(fn () => $this->publish($company, $actor, $this->data([$id], [$field => $value])), $field);
        }
        $this->invalid(fn () => $this->publish($company, $actor, $this->data()), 'ga_user_ids');
        $this->invalid(fn () => $this->publish($company, $actor, $this->data([$id, $id])), 'ga_user_ids.0');
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
        $this->assertDatabaseCount('maintenance_reminder_ga_recipients', 0);
    }

    public function test_permission_separation_and_account_eligibility(): void
    {
        $company = $this->company();
        $data = $this->data([$this->recipient()->id]);
        $reader = $this->user(['maintenance.preventive-reminders.config.view']);
        $this->assertTrue(Gate::forUser($reader)->allows('viewPreventiveReminderConfig', MaintenanceVehicleProfile::class));
        $this->forbidden(fn () => $this->publish($company, $reader, $data));
        $this->forbidden(fn () => $this->publish($company, $this->user(self::MANAGE, role: false), $data));
        $this->forbidden(fn () => $this->publish($company, $this->user(self::MANAGE, active: false), $data));
        $actor = $this->publisher();
        $actor->revokePermissionTo('maintenance.vehicles.manage-all-companies');
        $this->forbidden(fn () => $this->publish($company, $actor->fresh(), $data));
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
    }

    public function test_recipient_needs_active_account_and_existing_read_scope_and_receive_permission(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $valid = $this->recipient();
        $missingScope = $this->recipient();
        $missingScope->revokePermissionTo('maintenance.vehicles.view-all-companies');
        $missingDocs = $this->recipient();
        $missingDocs->revokePermissionTo('maintenance.documents.view');
        $missingReceive = $this->recipient();
        $missingReceive->revokePermissionTo('maintenance.preventive-reminders.receive');
        foreach ([$this->user(self::RECEIVE, active: false)->id, $this->user(self::RECEIVE, role: false)->id,
            $missingScope->id, $missingDocs->id, $missingReceive->id, $actor->id, 999999999] as $id) {
            $this->invalid(fn () => $this->publish($company, $actor, $this->data([$valid->id, $id])), 'ga_user_ids');
        }
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
        $this->assertDatabaseCount('maintenance_reminder_ga_recipients', 0);
        $this->assertFalse(Gate::forUser($valid)->allows('managePreventiveReminderConfig', MaintenanceVehicleProfile::class));
        $this->assertFalse($this->publish($company, $actor, $this->data([$valid->id]))['replayed']);
    }

    public function test_replay_requires_fresh_authorization_but_does_not_regrant_recipient_access(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $recipient = $this->recipient();
        $data = $this->data([$recipient->id]);
        $this->publish($company, $actor, $data);
        $recipient->revokePermissionTo('maintenance.preventive-reminders.receive');
        $this->assertTrue($this->publish($company, $actor, $data)['replayed']);
        $this->assertFalse(Gate::forUser($recipient->fresh())->allows('receivePreventiveReminders', MaintenanceVehicleProfile::class));
        $stale = $actor->fresh();
        DB::table('users')->where('id', $actor->id)->update(['is_active' => false]);
        $this->forbidden(fn () => $this->publish($company, $stale, $data));
    }

    public function test_resolver_does_not_fall_back_from_invalid_newer_effective_configuration(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $this->publish($company, $actor, $this->data([$this->recipient()->id]));
        $new = new MaintenanceReminderConfigVersion();
        $new->forceFill([
            'company_id' => $company->id, 'effective_from' => '2027-04-01',
            'enabled' => true, 'published_by' => $actor->id, 'published_at' => '2027-04-02 09:00:00',
            'reason' => 'Synthetic inconsistent imported history.',
        ])->save();
        $result = $this->resolve($company, '2027-04-01 09:00:00');
        $this->assertSame('invalid', $result['status']);
        $this->assertSame('effective_config_unreliable', $result['reason_code']);
        $this->assertSame($new->id, $result['version']->id);
        DB::table('maintenance_reminder_config_versions')->where('id', $new->id)->update(['published_at' => '2027-03-01 09:00:00']);
        $this->assertSame('invalid', $this->resolve($company, '2027-04-01 09:00:00')['status']);
    }

    public function test_unknown_company_is_not_created_implicitly(): void
    {
        $actor = $this->publisher();
        try {
            app(PublishPreventiveReminderConfig::class)->publish(999999999, $this->data([$this->recipient()->id]), $actor);
            $this->fail('Expected company not found.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Company::class, $exception->getModel());
        }
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
    }

    public function test_mapping_insert_failure_rolls_back_configuration_then_retry_succeeds(): void
    {
        $company = $this->company();
        $actor = $this->publisher();
        $data = $this->data([$this->recipient()->id, $this->recipient()->id]);
        $dispatcher = MaintenanceReminderGaRecipient::getEventDispatcher();
        MaintenanceReminderGaRecipient::setEventDispatcher(clone $dispatcher);
        MaintenanceReminderGaRecipient::created(static function (): void {
            throw new \RuntimeException('Synthetic mapping insert failure.');
        });
        try {
            try {
                $this->publish($company, $actor, $data);
                $this->fail('Expected rollback.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic mapping insert failure.', $exception->getMessage());
            }
        } finally {
            MaintenanceReminderGaRecipient::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('maintenance_reminder_config_versions', 0);
        $this->assertDatabaseCount('maintenance_reminder_ga_recipients', 0);
        $this->assertFalse($this->publish($company, $actor, $data)['replayed']);
        $this->assertDatabaseCount('maintenance_reminder_ga_recipients', 2);
    }
}
