<?php

namespace App\Support;

use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SafeCache
{
    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            return Cache::get($key, $default);
        } catch (Throwable $e) {
            self::report('get', $key, $e);

            return $default;
        }
    }

    public static function put(string $key, mixed $value, DateTimeInterface|DateInterval|int $ttl): bool
    {
        try {
            return Cache::put($key, $value, $ttl);
        } catch (Throwable $e) {
            self::report('put', $key, $e);

            return false;
        }
    }

    public static function add(string $key, mixed $value, DateTimeInterface|DateInterval|int $ttl): bool
    {
        try {
            return Cache::add($key, $value, $ttl);
        } catch (Throwable $e) {
            self::report('add', $key, $e);

            return false;
        }
    }

    public static function forever(string $key, mixed $value): bool
    {
        try {
            return Cache::forever($key, $value);
        } catch (Throwable $e) {
            self::report('forever', $key, $e);

            return false;
        }
    }

    public static function forget(string $key): bool
    {
        try {
            return Cache::forget($key);
        } catch (Throwable $e) {
            self::report('forget', $key, $e);

            return false;
        }
    }

    public static function forgetWithStale(string $key): bool
    {
        $primary = self::forget($key);
        $stale = self::forget(self::staleKey($key));

        return $primary || $stale;
    }

    public static function lock(string $key, int $seconds): ?Lock
    {
        try {
            return Cache::lock($key, $seconds);
        } catch (Throwable $e) {
            self::report('lock', $key, $e);

            return null;
        }
    }

    public static function release(?Lock $lock, string $key): void
    {
        if ($lock === null) {
            return;
        }

        try {
            $lock->release();
        } catch (Throwable $e) {
            self::report('release', $key, $e);
        }
    }

    public static function remember(string $key, DateTimeInterface|DateInterval|int $ttl, Closure $callback): mixed
    {
        try {
            return Cache::remember($key, $ttl, $callback);
        } catch (Throwable $e) {
            self::report('remember', $key, $e);

            return $callback();
        }
    }

    /**
     * Remember a value while keeping a longer-lived stale copy.
     *
     * Only one process may rebuild the value (cache lock). Requests that
     * arrive during a rebuild are served the stale copy instead of waiting
     * or triggering another expensive rebuild.
     */
    public static function rememberWithStale(
        string $key,
        DateTimeInterface|DateInterval|int $ttl,
        DateTimeInterface|DateInterval|int $staleTtl,
        Closure $callback,
    ): mixed {
        $fresh = self::get($key);

        if ($fresh !== null) {
            return $fresh;
        }

        $stale = self::get(self::staleKey($key));
        $lock = self::lock($key.':lock', 120);

        if ($lock !== null) {
            try {
                if ($lock->get()) {
                    try {
                        $fresh = self::get($key);

                        if ($fresh !== null) {
                            return $fresh;
                        }

                        $value = $callback();
                        self::put($key, $value, $ttl);
                        self::put(self::staleKey($key), $value, $staleTtl);

                        return $value;
                    } finally {
                        self::release($lock, $key.':lock');
                    }
                }
            } catch (Throwable $e) {
                self::report('lock', $key.':lock', $e);
            }
        }

        if ($stale !== null) {
            return $stale;
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            usleep(250_000);
            $fresh = self::get($key);

            if ($fresh !== null) {
                return $fresh;
            }
        }

        $value = $callback();
        self::put($key, $value, $ttl);
        self::put(self::staleKey($key), $value, $staleTtl);

        return $value;
    }

    private static function staleKey(string $key): string
    {
        return $key.':stale';
    }

    private static function report(string $operation, string $key, Throwable $e): void
    {
        Log::warning('cache_operation_failed', [
            'operation' => $operation,
            'key' => $key,
            'message' => $e->getMessage(),
        ]);
    }
}
