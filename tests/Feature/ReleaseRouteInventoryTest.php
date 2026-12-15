<?php

use Illuminate\Support\Facades\Artisan;

it('lists application routes without exposing an unimplemented Xero webhook', function () {
    expect(Artisan::call('route:list', ['--except-vendor' => true, '--json' => true]))->toBe(0);

    $routes = collect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->keyBy('uri');

    expect($routes->has('api/webhooks/xero'))->toBeFalse()
        ->and($routes->has('api/webhooks/qbo'))->toBeTrue()
        ->and($routes->has('api/xero/connect'))->toBeTrue()
        ->and($routes->has('api/xero/callback'))->toBeTrue()
        ->and($routes->has('api/xero/connections/{connection}/sync'))->toBeTrue();
});
