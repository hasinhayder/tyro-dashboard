<?php

use HasinHayder\TyroDashboard\Http\Controllers\WidgetsController;
use Illuminate\Support\Facades\Http;

it('returns the rates of the first provider', function () {
    Http::fake([
        'open.er-api.com/*' => Http::response([
            'result' => 'success',
            'base_code' => 'USD',
            'rates' => ['USD' => 1, 'EUR' => 0.9],
            'time_last_update_unix' => 1700000000,
        ]),
    ]);

    $data = (new WidgetsController)->fxRates('usd')->getData(true);

    expect($data['provider'])->toBe('open.er-api.com')
        ->and($data['rates'])->toBe(['USD' => 1, 'EUR' => 0.9]);
    Http::assertSentCount(1);
});

it('uses the ECB rates when the first provider is down', function () {
    Http::fake([
        'open.er-api.com/*' => Http::response('', 503),
        'allratestoday.com/*' => Http::response(['base' => 'USD', 'date' => '2026-12-30', 'rates' => ['EUR' => 0.9]]),
    ]);

    $data = (new WidgetsController)->fxRates('USD')->getData(true);

    expect($data)->toBe([
        'base' => 'USD',
        'rates' => ['USD' => 1, 'EUR' => 0.9],
        'time_last_update_unix' => 1798588800,
        'provider' => 'allratestoday.com',
    ]);
});

it('keeps the error when the ECB rates do not cover the base currency', function () {
    Http::fake([
        'open.er-api.com/*' => Http::response('', 503),
        'allratestoday.com/*' => Http::response(['message' => 'not found'], 404),
    ]);

    $response = (new WidgetsController)->fxRates('AED');

    expect($response->getStatusCode())->toBe(502)
        ->and($response->getData(true)['error'])->toBe('FX provider returned an error');
});
