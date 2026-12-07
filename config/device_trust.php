<?php

// Independent, opt-in integration pilot. None of the existing App or node routes
// read this configuration. Each site runs a separate panel/database.
$nodes = json_decode((string)env('DEVICE_TRUST_TEST_NODES', '{}'), true);
$ids = explode(',', (string)env('DEVICE_TRUST_TEST_USER_IDS', ''));

return [
    'legacy_migration' => env('DEVICE_TRUST_LEGACY_MIGRATION', false) === true,
    'enabled' => env('DEVICE_TRUST_ENABLED', false) === true,
    'test_user_ids' => array_values(array_unique(array_map('intval', array_filter(
        array_map('trim', $ids),
        static fn ($id) => ctype_digit($id) && (int)$id > 0
    )))),
    'nodes' => is_array($nodes) ? $nodes : [],
    'rule_version' => 1,
];
