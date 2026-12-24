<?php

namespace App\Http\Middleware;

use App\Support\RequestContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = RequestContext::id();

        $response = $next($request);

        if ($requestId !== null) {
            $response->headers->set('X-Request-Id', $requestId);
        }

        return $response;
    }
}
