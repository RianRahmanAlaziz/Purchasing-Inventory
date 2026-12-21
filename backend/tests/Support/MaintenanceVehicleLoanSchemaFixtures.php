<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoanEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

trait MaintenanceVehicleLoanSchemaFixtures
{
    private function fixture(): array
    {
        $borrower = User::factory()->create(['is_active' => true]);
        $officer = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT LOAN '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'LOAN-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic operational vehicle',
            'asset_type' => 'vehicle', 'registration_source' => 'legacy_manual',
            'registered_by' => $officer->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        $profile = new MaintenanceVehicleProfile();
        $profile->forceFill([
            'asset_id' => $asset->id, 'fleet_number' => 'FL-'.Str::upper(Str::random(10)),
            'brand' => 'Synthetic', 'model' => 'Vehicle', 'meter_mode' => 'odometer_km',
            'created_by' => $officer->id,
        ])->save();

        return [$asset->refresh(), $company, $borrower, $officer, $profile->refresh()];
    }

    private function loanAttributes(array $fixture, array $changes = []): array
    {
        [$asset, $company, $borrower] = $fixture;
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        return array_replace([
            'loan_no' => 'TEST-LOAN-'.Str::uuid(), 'asset_id' => $asset->id, 'company_id' => $company->id,
            'borrower_id' => $borrower->id, 'planned_start_at' => $now->addHour(),
            'planned_end_at' => $now->addHours(3), 'purpose' => 'Synthetic operational trip',
            'status' => 'requested', 'created_at' => $now,
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ], $changes);
    }

    private function loan(array $fixture, array $changes = []): MaintenanceVehicleLoan
    {
        $row = new MaintenanceVehicleLoan();
        $row->forceFill($this->loanAttributes($fixture, $changes))->save();

        return $row->refresh();
    }

    private function event(MaintenanceVehicleLoan $loan, User $actor, array $changes = []): MaintenanceVehicleLoanEvent
    {
        $row = new MaintenanceVehicleLoanEvent();
        $row->forceFill(array_replace([
            'vehicle_loan_id' => $loan->id, 'sequence_no' => 1, 'event_type' => 'approve',
            'from_status' => 'requested', 'to_status' => 'approved', 'actor_id' => $actor->id,
            'reason' => 'Synthetic decision', 'odometer_km' => null, 'condition_note' => null,
            'created_at' => CarbonImmutable::now('UTC')->startOfSecond(),
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ], $changes))->save();

        return $row->refresh();
    }

    private function handoverFields(): array
    {
        return ['sequence_no' => 2, 'event_type' => 'handover', 'from_status' => 'approved',
            'to_status' => 'handed_over', 'odometer_km' => '12345.125', 'condition_note' => 'Synthetic handover condition'];
    }

    private function returnFields(): array
    {
        return ['sequence_no' => 3, 'event_type' => 'return', 'from_status' => 'handed_over',
            'to_status' => 'returned', 'odometer_km' => '12355.250', 'condition_note' => 'Synthetic return condition'];
    }
}
