<?php

namespace App\Support;

final class CatalogCache
{
    private const VERSION_KEY = 'catalog:cache_version';

    public static function version(): int
    {
        return (int) SafeCache::get(self::VERSION_KEY, 1);
    }

    public static function invalidate(): void
    {
        SafeCache::forever(self::VERSION_KEY, self::version() + 1);
    }
}
