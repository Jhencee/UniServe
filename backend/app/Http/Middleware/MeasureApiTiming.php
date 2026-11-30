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
        $response = $next($request);
        $milliseconds = (hrtime(true) - $start) / 1_000_000;
        $response->headers->set('Server-Timing', 'app;dur='.number_format($milliseconds, 2, '.', ''));

        $origin = $request->headers->get('Origin');
        if ($origin && in_array($origin, config('cors.allowed_origins', []), true)) {
            $response->headers->set('Timing-Allow-Origin', $origin);
        }
        return $response;
    }
}
