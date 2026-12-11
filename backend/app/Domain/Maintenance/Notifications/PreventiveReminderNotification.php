<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Notifications;

use App\Domain\Maintenance\Models\MaintenanceReminderDelivery;
use Ramsey\Uuid\Uuid;

/** Minimal in-app payload; no document number, file, user data or free text. */
final class PreventiveReminderNotification
{
    public const TYPE = 'maintenance_preventive_reminder';

    public static function id(int $deliveryId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'urn:ris:maintenance:preventive-reminder:delivery:v1:'.$deliveryId)->toString();
    }

    public static function data(MaintenanceReminderDelivery $delivery, array $candidate): array
    {
        $presentation = self::presentation($candidate['kind'], $candidate['stage']);

        return [
            'delivery_id' => $delivery->id,
            'signal_id' => $delivery->signal_id,
            'owner_company_id' => $delivery->owner_company_id,
            'vehicle_profile_id' => $delivery->vehicle_profile_id,
            'asset_id' => $candidate['asset_id'],
            'kind' => $candidate['kind'],
            'stage' => $candidate['stage'],
            'repeat_slot' => $delivery->repeat_slot,
            'as_of_date' => $candidate['as_of_date'],
            ...$presentation,
            'document_type' => $candidate['details']['document_type'] ?? null,
            'target_date' => $candidate['details']['target_date'] ?? null,
        ];
    }

    public static function presentation(string $kind, string $stage): array
    {
        $title = match ($kind) {
            'service' => 'Pengingat servis',
            'document_expiry' => 'Pengingat masa berlaku dokumen',
            'document_check' => 'Pengingat pemeriksaan dokumen',
        };
        $message = match ($stage) {
            'due_soon', 'expiring_soon' => 'Mendekati batas waktu atau ambang yang ditetapkan.',
            'due', 'expires_today' => 'Telah mencapai batas yang ditetapkan.',
            'overdue', 'expired' => 'Telah melewati batas yang ditetapkan.',
        };

        return ['title' => $title, 'message' => $message];
    }
}
