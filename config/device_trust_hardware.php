<?php

// Independent attestors verify platform evidence and sign on their own trusted servers.
$providers = json_decode((string)env('DEVICE_TRUST_HARDWARE_PROVIDERS', '{}'), true);

return [
    'enabled' => env('DEVICE_TRUST_HARDWARE_ENABLED', false) === true,
    'android_ssaid_recovery' => env('DEVICE_TRUST_ANDROID_SSAID_RECOVERY', false) === true,
    'windows_hwid_recovery' => env('DEVICE_TRUST_WINDOWS_HWID_RECOVERY', false) === true,
    // A cloned or virtualised machine can share one Windows identifier. After this many takeovers
    // by distinct installs within the window, further automatic recovery of that DVE is refused.
    'windows_hwid_max_takeovers' => (int)env('DEVICE_TRUST_WINDOWS_HWID_MAX_TAKEOVERS', 3),
    'windows_hwid_takeover_window_days' => (int)env('DEVICE_TRUST_WINDOWS_HWID_TAKEOVER_WINDOW_DAYS', 7),
    'site_id' => (string)env('DEVICE_TRUST_HARDWARE_SITE_ID', ''),
    'id_key' => (string)env('DEVICE_TRUST_HARDWARE_ID_KEY', ''),
    'providers' => is_array($providers) ? $providers : [],
];
