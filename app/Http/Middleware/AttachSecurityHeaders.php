<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AttachSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $headers = $response->headers;

        if (! $headers->has('X-Content-Type-Options')) {
            $headers->set('X-Content-Type-Options', 'nosniff');
        }
        if (! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'DENY');
        }
        if (! $headers->has('Referrer-Policy')) {
            $headers->set('Referrer-Policy', 'no-referrer');
        }
        if (! $headers->has('Permissions-Policy')) {
            $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        }

        if ($request->is('api/*') && ! $headers->has('X-Robots-Tag')) {
            $headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        if ($request->isSecure() && ! $headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if ($this->requiresNoStore($request)) {
            $cacheControl = (string) $headers->get('Cache-Control', '');
            if (! str_contains(strtolower($cacheControl), 'no-store')) {
                $headers->set('Cache-Control', 'no-store, private');
            }
        }

        return $response;
    }

    private function requiresNoStore(Request $request): bool
    {
        if ($request->is('api/v1/auth/*', 'api/v1/me', 'api/v1/me/*', 'api/v1/admin/*', 'api/v1/payments/*', 'api/v1/subscriptions/*')) {
            return true;
        }

        return $request->is('api/*') && $request->user() !== null;
    }
}
