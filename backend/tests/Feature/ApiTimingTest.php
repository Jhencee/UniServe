<?php

use App\Http\Middleware\MeasureApiTiming;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

test('api timing reports only the duration and permits the configured frontend', function () {
    config(['cors.allowed_origins' => ['https://example.test']]);
    $request = Request::create('/api/queue', 'GET', server: ['HTTP_ORIGIN' => 'https://example.test']);
    $response = (new MeasureApiTiming())->handle($request, fn () => new Response('ok', 200));

    expect($response->getContent())->toBe('ok')
        ->and($response->headers->get('Server-Timing'))->toMatch('/^app;dur=\d+\.\d{2}(, prep;dur=\d+\.\d{2})?$/')
        ->and($response->headers->get('Timing-Allow-Origin'))->toBe('https://example.test');
});

test('api timing does not grant timing access to an unconfigured origin', function () {
    config(['cors.allowed_origins' => ['https://example.test']]);
    $request = Request::create('/api/queue', 'GET', server: ['HTTP_ORIGIN' => 'https://other.test']);
    $response = (new MeasureApiTiming())->handle($request, fn () => new Response('', 200));

    expect($response->headers->get('Timing-Allow-Origin'))->toBeNull();
});
