<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Add baseline security headers to the response.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return self::apply($next($request), $request);
    }

    /**
     * Apply the baseline security headers to a response.
     */
    public static function apply(Response $response, ?Request $request = null): Response
    {
        header_remove('X-Powered-By');

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=()',
        );

        $csp = config('security.csp', []);

        if (($csp['enabled'] ?? false) && is_string($csp['policy'] ?? null) && $csp['policy'] !== '') {
            $policy = $csp['policy'];

            if (is_string($csp['report_uri'] ?? null) && $csp['report_uri'] !== '') {
                $policy .= '; report-uri '.$csp['report_uri'];
            }

            $header = ($csp['mode'] ?? 'report-only') === 'enforce'
                ? 'Content-Security-Policy'
                : 'Content-Security-Policy-Report-Only';

            $response->headers->set($header, $policy);
        }

        if ($request?->isSecure() && app()->isProduction()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000; includeSubDomains',
            );
        }

        return $response;
    }
}
