<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\RequestContext;
use App\Support\TokenUsage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class ClientAuth
{
    private function extractTokenFromCookieHeader(?string $cookieHeader): ?string
    {
        if (! $cookieHeader) {
            return null;
        }

        foreach (explode(';', $cookieHeader) as $cookiePart) {
            [$name, $value] = array_pad(explode('=', trim($cookiePart), 2), 2, null);
            if ($name === 'client_token' && $value !== null && $value !== '') {
                return urldecode($value);
            }
        }

        return null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $rawToken = $request->cookie('client_token');
        $token = is_string($rawToken) ? urldecode($rawToken) : null;
        $rawCookieHeader = $request->headers->get('cookie');

        if (! $token) {
            $token = $this->extractTokenFromCookieHeader($rawCookieHeader);
        }

        $tokenId = $token !== null && str_contains($token, '|')
            ? explode('|', $token, 2)[0]
            : null;

        if (config('logging.auth_debug', false)) {
            Log::info('ClientAuth middleware check', [
                'request_id' => RequestContext::id(),
                'path' => $request->path(),
                'has_token' => $token !== null,
                'token_id' => $tokenId,
                'has_cookie_header' => (bool) $rawCookieHeader,
            ]);
        }

        if (! $token) {
            if (config('logging.auth_debug', false)) {
                Log::info('ClientAuth redirecting to login because token missing', [
                    'request_id' => RequestContext::id(),
                    'path' => $request->path(),
                ]);
            }

            return redirect()->route('client.login');
        }

        $accessToken = PersonalAccessToken::findToken($token);
        $tokenable = $accessToken?->tokenable;
        $expired = $accessToken?->expires_at?->isPast() ?? false;

        if (! $accessToken || $expired || ! $tokenable instanceof User || ! $tokenable->isClient()) {
            if (config('logging.auth_debug', false)) {
                Log::info('ClientAuth redirecting to login because token invalid', [
                    'request_id' => RequestContext::id(),
                    'path' => $request->path(),
                    'token_id' => $tokenId,
                ]);
            }

            return redirect()->route('client.login')->withCookie(cookie()->forget('client_token'));
        }

        TokenUsage::touch($accessToken);

        return $next($request);
    }
}
