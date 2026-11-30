<?php

use Illuminate\Support\Facades\Artisan;
use Tailcove\Laravel\TailcoveServiceProvider;

it('defines a tailcove log channel for an app that has none, so LOG_STACK is all it takes', function () {
    config(['logging.channels' => collect(config('logging.channels'))->except('tailcove')->all()]);

    (new TailcoveServiceProvider($this->app))->register();

    expect(config('logging.channels.tailcove'))->toBe(['driver' => 'tailcove']);
});

it('keeps a tailcove channel the app defines itself', function () {
    config(['logging.channels.tailcove' => ['driver' => 'tailcove', 'level' => 'error']]);

    (new TailcoveServiceProvider($this->app))->register();

    expect(config('logging.channels.tailcove'))->toBe(['driver' => 'tailcove', 'level' => 'error']);
});

it('registers the install and tail commands', function () {
    expect(Artisan::all())->toHaveKeys(['tailcove:install', 'tailcove:tail']);
});
