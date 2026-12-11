<?php

return [
    'preventive_reminders' => [
        // Independent operational stop switch. Never enable merely by
        // publishing a company configuration. Restart long-lived workers
        // after changing cached configuration.
        'delivery_enabled' => env('MAINTENANCE_PREVENTIVE_REMINDER_DELIVERY_ENABLED', false),
    ],
];
