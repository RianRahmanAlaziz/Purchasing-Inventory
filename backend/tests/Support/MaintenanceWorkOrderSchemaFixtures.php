<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvent;
use App\Models\User;
use Illuminate\Support\Str;

trait MaintenanceWorkOrderSchemaFixtures
{
    private function fixture(): array
    {
        $actor = User::factory()->create(['is_active' => true]);
        $company = Company::query()->create(['name' => 'PT WO '.Str::random(12)]);
        $asset = new MaintenanceAsset();
        $asset->forceFill([
            'company_id' => $company->id, 'sequence_number' => 1,
            'asset_code' => 'WO-'.Str::upper(Str::random(16)), 'asset_name' => 'Synthetic asset',
            'asset_type' => 'office_asset', 'registration_source' => 'legacy_manual',
            'registered_by' => $actor->id, 'registered_at' => now(), 'is_active' => true,
        ])->save();
        $request = new MaintenanceRequest();
        $request->forceFill([
            'request_no' => 'WO-REQ-'.Str::uuid(), 'source_system' => 'local',
            'requester_id' => $actor->id, 'recorded_by' => $actor->id,
            'reported_asset_text' => 'Synthetic asset', 'description' => 'Synthetic report',
            'created_at' => now(), 'idempotency_key' => (string) Str::uuid(),
            'fingerprint' => hash('sha256', (string) Str::uuid()),
        ])->save();

        return [$request->refresh(), $asset->refresh(), $company, $actor];
    }

    private function workOrderAttributes(array $fixture, array $changes = []): array
    {
        [$request, $asset, $company, $actor] = $fixture;
        return array_replace([
            'work_order_no' => 'TEST-WO-'.Str::uuid(),
            'request_id' => $request->id, 'asset_id' => $asset->id, 'company_id' => $company->id,
            'work_type' => 'corrective', 'status' => 'draft', 'scope_description' => 'Synthetic scope',
            'created_by' => $actor->id, 'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ], $changes);
    }

    private function workOrder(array $fixture, array $changes = []): MaintenanceWorkOrder
    {
        $row = new MaintenanceWorkOrder();
        $row->forceFill($this->workOrderAttributes($fixture, $changes))->save();

        return $row->refresh();
    }

    private function eventAttributes(MaintenanceWorkOrder $wo, array $changes = []): array
    {
        $actor = User::factory()->create(['is_active' => true]);
        return array_replace([
            'work_order_id' => $wo->id, 'sequence_no' => 1,
            'event_type' => 'assign', 'from_status' => 'draft', 'to_status' => 'assigned',
            'actor_id' => $actor->id, 'assignee_id' => $actor->id, 'planned_at' => now(),
            'execution_mode' => 'internal', 'reason' => 'Synthetic assignment', 'created_at' => now(),
            'idempotency_key' => (string) Str::uuid(), 'fingerprint' => hash('sha256', (string) Str::uuid()),
        ], $changes);
    }

    private function event(MaintenanceWorkOrder $wo, array $changes = []): MaintenanceWorkOrderEvent
    {
        $row = new MaintenanceWorkOrderEvent();
        $row->forceFill($this->eventAttributes($wo, $changes))->save();

        return $row->refresh();
    }
}
