<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Catalog / Search Cache TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | Short-lived caches for read-heavy endpoints. Cache versions are bumped on
    | catalog/upload changes so stale data is not served after updates.
    |
    */

    'products_cache_ttl_seconds' => (int) env('CATALOG_PRODUCTS_CACHE_TTL', 45),

    'search_cache_ttl_seconds' => (int) env('SEARCH_CACHE_TTL', 45),

    'search_filtered_cache_ttl_seconds' => (int) env('SEARCH_FILTERED_CACHE_TTL', 30),

];
