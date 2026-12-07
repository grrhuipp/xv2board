<?php

// Independent attestors verify platform evidence and sign on their own trusted servers.
$providers = json_decode((string)env('DEVICE_TRUST_HARDWARE_PROVIDERS', '{}'), true);

return [
    'enabled' => env('DEVICE_TRUST_HARDWARE_ENABLED', false) === true,
    'android_ssaid_recovery' => env('DEVICE_TRUST_ANDROID_SSAID_RECOVERY', false) === true,
    'site_id' => (string)env('DEVICE_TRUST_HARDWARE_SITE_ID', ''),
    'id_key' => (string)env('DEVICE_TRUST_HARDWARE_ID_KEY', ''),
    'providers' => is_array($providers) ? $providers : [],
];
