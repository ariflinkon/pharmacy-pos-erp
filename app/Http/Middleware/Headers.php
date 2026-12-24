<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class Headers
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'no-referrer');
        $h->set('X-Frame-Options', 'SAMEORIGIN');
        $h->set('Permissions-Policy', 'camera=(self), geolocation=(), microphone=()');
        $h->set('X-Robots-Tag', 'noindex, nofollow');
        // 'wasm-unsafe-eval' is for the barcode reader that comes with the app; no text is ever run as code.
        if (! $h->has('Content-Security-Policy')) {
            $h->set('Content-Security-Policy', "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'; font-src 'self' data:; worker-src 'self' blob:; media-src 'self' blob:; frame-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
        }
        if ($request->is('api/*')) {
            $h->set('Cache-Control', 'no-store');
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
