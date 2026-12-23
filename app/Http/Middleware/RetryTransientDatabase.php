<?php

namespace App\Http\Middleware;

use App\Support\DatabaseError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RetryTransientDatabase
{
    /**
     * Retry a transient DB connection failure once for idempotent requests.
     *
     * This middleware is opt-in through config('database.retry_on_transient')
     * so it can be enabled only if switching to the Unix socket and moving
     * sessions/cache off the database is not enough on shared hosting.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('database.retry_on_transient', false)
            || ! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        try {
            return $next($request);
        } catch (Throwable $e) {
            if (DatabaseError::transientCode($e) === null || headers_sent()) {
                throw $e;
            }

            try {
                DB::disconnect();
                DB::reconnect();
            } catch (Throwable) {
                throw $e;
            }

            usleep(200_000);

            return $next($request);
        }
    }
}
