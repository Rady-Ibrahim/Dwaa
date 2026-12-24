<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Rate Limits (requests per minute)
    |--------------------------------------------------------------------------
    |
    | Named limiters are defined in AppServiceProvider and keyed by the
    | authenticated user/token when available, falling back to client IP.
    |
    */

    'products_per_minute' => (int) env('RATE_LIMIT_PRODUCTS_PER_MINUTE', 60),

    'search_per_minute' => (int) env('RATE_LIMIT_SEARCH_PER_MINUTE', 30),

    'login_per_minute' => (int) env('RATE_LIMIT_LOGIN_PER_MINUTE', 10),

    'login_device_per_minute' => (int) env('RATE_LIMIT_LOGIN_DEVICE_PER_MINUTE', 5),

];
