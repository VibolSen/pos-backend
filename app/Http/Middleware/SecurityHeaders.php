<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Services\SecurityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*') && !$request->isMethod('OPTIONS') && !SecurityService::isIpAllowed($request)) {
            AuditLogger::log($request, 'security.ip_blocked', 'security', null, 'Blocked request from untrusted IP ' . $request->ip());
            $response = response()->json([
                'status' => 'error',
                'message' => 'Access denied from your IP address (' . $request->ip() . ').',
            ], 403);
        } else {
            /** @var Response $response */
            $response = $next($request);
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        return $response;
    }
}
