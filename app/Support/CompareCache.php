<?php

namespace App\Support;

final class CompareCache
{
    public static function platformKey(): string
    {
        return 'platform_compare_products_cache_v5';
    }

    public static function uploadKey(int $uploadId): string
    {
        return "upload_compare_cache_v5_{$uploadId}";
    }

    public static function invalidatePlatform(): void
    {
        SafeCache::forgetWithStale(self::platformKey());
    }

    public static function invalidateUpload(int $uploadId): void
    {
        SafeCache::forgetWithStale(self::uploadKey($uploadId));
    }

    public static function invalidateUploads(iterable $uploadIds): void
    {
        foreach ($uploadIds as $uploadId) {
            if ($uploadId === null || $uploadId === '') {
                continue;
            }

            self::invalidateUpload((int) $uploadId);
        }
    }

    public static function invalidateSearch(): void
    {
        SearchCache::invalidate();
    }

    public static function invalidateCatalog(): void
    {
        CatalogCache::invalidate();
    }

    public static function invalidateAfterBulkCleanup(iterable $uploadIds = []): void
    {
        self::invalidatePlatform();
        self::invalidateUploads($uploadIds);
        self::invalidateSearch();
        self::invalidateCatalog();
    }
}
