<?php

return [
    'preventive_reminders' => [
        // Separate opt-in for scheduled collection and pristine handoff.
        'automation_enabled' => env('MAINTENANCE_PREVENTIVE_REMINDER_AUTOMATION_ENABLED', false),
        // Independent operational stop switch. Never enable merely by
        // publishing a company configuration. Restart long-lived workers
        // after changing cached configuration.
        'delivery_enabled' => env('MAINTENANCE_PREVENTIVE_REMINDER_DELIVERY_ENABLED', false),
    ],
];
