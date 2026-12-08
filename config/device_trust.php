<?php

// Independent, opt-in integration pilot. None of the existing App or node routes
// read this configuration. Each site runs a separate panel/database.
$nodes = json_decode((string)env('DEVICE_TRUST_TEST_NODES', '{}'), true);
$ids = explode(',', (string)env('DEVICE_TRUST_TEST_USER_IDS', ''));

return [
    'legacy_migration' => env('DEVICE_TRUST_LEGACY_MIGRATION', false) === true,
    'legacy_history_days' => (int)env('DEVICE_TRUST_LEGACY_HISTORY_DAYS', 0),
    'legacy_history_ceiling' => (int)env('DEVICE_TRUST_LEGACY_HISTORY_CEILING', 1),
    'daily_cache' => env('DEVICE_TRUST_DAILY_CACHE', true) === true,
    'enabled' => env('DEVICE_TRUST_ENABLED', false) === true,
    'registration_mode' => env('DEVICE_TRUST_REGISTRATION_MODE', 'off'),
    'registration_max_accounts' => (int)env('DEVICE_TRUST_REGISTRATION_MAX_ACCOUNTS', 3),
    'registration_window_minutes' => (int)env('DEVICE_TRUST_REGISTRATION_WINDOW_MINUTES', 1440),
    'test_user_ids' => array_values(array_unique(array_map('intval', array_filter(
        array_map('trim', $ids),
        static fn ($id) => ctype_digit($id) && (int)$id > 0
    )))),
    'nodes' => is_array($nodes) ? $nodes : [],
    'rule_version' => 1,
];
