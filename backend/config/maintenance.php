<?php

return [
    'preventive_reminders' => [
        // Orphan redrive is separately opt-in, bounded to one per intent.
        'orphan_recovery_enabled' => env('MAINTENANCE_PREVENTIVE_REMINDER_ORPHAN_RECOVERY_ENABLED', false),
        // Separate opt-in for scheduled collection and pristine handoff.
        'automation_enabled' => env('MAINTENANCE_PREVENTIVE_REMINDER_AUTOMATION_ENABLED', false),
        // Independent operational stop switch. Never enable merely by
        // publishing a company configuration. Restart long-lived workers
        // after changing cached configuration.
        'delivery_enabled' => env('MAINTENANCE_PREVENTIVE_REMINDER_DELIVERY_ENABLED', false),
    ],
];
