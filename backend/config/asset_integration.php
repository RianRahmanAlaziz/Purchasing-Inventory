<?php

// Opt-in: activate only after database migration and successful integration regression.
return ['conflict_guard_enabled' => (bool) env('ASSET_CONFLICT_GUARD_ENABLED', false)];
