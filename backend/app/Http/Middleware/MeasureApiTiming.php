<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MeasureApiTiming
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = hrtime(true);
        $preparation = defined('LARAVEL_START') ? max(0, (microtime(true) - LARAVEL_START) * 1000) : null;
        $response = $next($request);
        $milliseconds = (hrtime(true) - $start) / 1_000_000;
        $timing = 'app;dur='.number_format($milliseconds, 2, '.', '');
        if ($preparation !== null) $timing .= ', prep;dur='.number_format($preparation, 2, '.', '');
        $response->headers->set('Server-Timing', $timing);

        $origin = $request->headers->get('Origin');
        if ($origin && in_array($origin, config('cors.allowed_origins', []), true)) {
            $response->headers->set('Timing-Allow-Origin', $origin);
        }
        return $response;
    }
}
