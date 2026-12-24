<?php

namespace App\Http\Middleware;

use App\Support\DatabaseError;
use App\Support\RequestContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RetryTransientDatabase
{
    /**
     * Retry a transient DB connection failure a bounded number of times for
     * idempotent (GET/HEAD) requests, with exponential backoff and jitter.
     *
     * Mutations are never replayed to avoid duplicate side effects. When the
     * retry budget is exhausted a 503 with Retry-After is returned.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $maxAttempts = max(1, (int) config('database.retry_max_attempts', 2));

        if (! config('database.retry_on_transient', false)
            || ! in_array($request->method(), ['GET', 'HEAD'], true)
            || $maxAttempts <= 1) {
            return $next($request);
        }

        $attempt = 1;

        while (true) {
            try {
                return $next($request);
            } catch (Throwable $e) {
                $code = DatabaseError::transientCode($e);

                if ($code === null || headers_sent()) {
                    throw $e;
                }

                if ($attempt >= $maxAttempts) {
                    try {
                        Log::warning('db_connection_retries_exhausted', [
                            'request_id' => RequestContext::id(),
                            'mysql_error_code' => $code,
                            'attempts' => $attempt,
                            'request_method' => $request->method(),
                            'request_path' => $request->path(),
                        ]);
                    } catch (Throwable) {
                    }

                    return $this->unavailableResponse($request);
                }

                try {
                    DB::disconnect();
                    DB::reconnect();
                } catch (Throwable) {
                    // Reconnect failures are retried within the same bounded budget.
                }

                $this->backoff($attempt);
                $attempt++;
            }
        }
    }

    private function backoff(int $attempt): void
    {
        $baseMs = max(1, (int) config('database.retry_base_delay_ms', 200));
        $maxMs = max($baseMs, (int) config('database.retry_max_delay_ms', 1500));
        $delayMs = min($maxMs, $baseMs * (2 ** ($attempt - 1)));
        $delayMs += random_int(0, $baseMs);

        usleep($delayMs * 1000);
    }

    private function unavailableResponse(Request $request): Response
    {
        $message = 'الخدمة غير متاحة مؤقتاً. يرجى المحاولة لاحقاً.';
        $retryAfter = (string) max(1, (int) config('database.retry_after_seconds', 3));

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()
                ->json(['status' => 'error', 'message' => $message], 503)
                ->header('Retry-After', $retryAfter);
        }

        return response()
            ->view('errors.safe', ['message' => $message], 503)
            ->header('Retry-After', $retryAfter);
    }
}
