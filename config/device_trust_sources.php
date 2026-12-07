<?php

return [
    'enabled' => env('DEVICE_TRUST_SOURCE_ENABLED', false) === true,
    'min_overlap_seconds' => (int)env('DEVICE_TRUST_SOURCE_MIN_OVERLAP_SECONDS', 10),
    'repeat_window_seconds' => (int)env('DEVICE_TRUST_SOURCE_REPEAT_WINDOW_SECONDS', 604800),
    'hold_seconds' => (int)env('DEVICE_TRUST_SOURCE_HOLD_SECONDS', 86400),
];
