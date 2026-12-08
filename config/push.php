<?php

return [
    // How long an Android device counts as reachable after it last confirmed its token.
    'android_fresh_days' => (int) env('PUSH_ANDROID_FRESH_DAYS', 14),
];
