<?php

use Illuminate\Support\Facades\Log;
use Tailcove\Laravel\Support\Flag;
use Tailcove\Laravel\Tailcove;

beforeEach(function () {
    config(['logging.channels.tailcove' => [
        'driver' => 'tailcove',
        'level' => 'debug',
    ]]);
    config([
        'tailcove.endpoint' => $this->endpoint,
        'tailcove.token' => 'test-token',
        'tailcove.batch_size' => 1,
    ]);
});

afterEach(function () {
    Tailcove::beforeSend(null);
});

function sentThroughChannel($socket, string $message, array $context = []): array
{
    Log::channel('tailcove')->error($message, $context);

    return tailcovePayload(acceptOneRequest($socket))[0];
}

it('masks secrets by default', function () {
    expect(config('tailcove.mask_secrets'))->toBeTrue()
        ->and(config('tailcove.secret_keys'))->toBe([]);

    $entry = sentThroughChannel($this->socket, 'db_password=hunter2', ['api_key' => 'k_123']);

    expect($entry['message'])->toBe('db_password=[redacted]')
        ->and($entry['context']['api_key'])->toBe('[redacted]');
});

it('turns masking off for an explicit off value', function (mixed $value) {
    config(['tailcove.mask_secrets' => $value]);

    $entry = sentThroughChannel($this->socket, 'db_password=hunter2', ['api_key' => 'k_123']);

    expect($entry['message'])->toBe('db_password=hunter2')
        ->and($entry['context']['api_key'])->toBe('k_123');
})->with([false, 'false', '0', 'off', 'no']);

it('keeps masking on for anything else', function (mixed $value) {
    config(['tailcove.mask_secrets' => $value]);

    $entry = sentThroughChannel($this->socket, 'db_password=hunter2');

    expect($entry['message'])->toBe('db_password=[redacted]');
})->with(['', 'flase', 'disabled', null]);

it('lets a channel override the masking setting', function () {
    config(['logging.channels.tailcove.mask_secrets' => 'off']);

    $entry = sentThroughChannel($this->socket, 'db_password=hunter2');

    expect($entry['message'])->toBe('db_password=hunter2');
});

it('masks the extra secret keys from config', function (mixed $keys) {
    config(['tailcove.secret_keys' => $keys]);

    $entry = sentThroughChannel($this->socket, 'customer_ssn=123-45-6789', ['customer_ssn' => '123-45-6789', 'iban' => 'DE89']);

    expect($entry['message'])->toBe('customer_ssn=[redacted]')
        ->and($entry['context']['customer_ssn'])->toBe('[redacted]')
        ->and($entry['context']['iban'])->toBe('[redacted]');
})->with([
    'array' => [['customer_ssn', 'iban']],
    'comma string' => ['customer_ssn, iban'],
]);

it('runs the beforeSend hook on lines logged through the channel', function () {
    Tailcove::beforeSend(function (array $entry): array {
        $entry['context']['deploy'] = 'v42';

        return $entry;
    });

    $entry = sentThroughChannel($this->socket, 'hello');

    expect($entry['context']['deploy'])->toBe('v42');
});

it('reads the masking env variables strictly', function (array $env, bool $masking, array $keys) {
    foreach ($env as $name => $value) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    try {
        $config = require __DIR__.'/../../config/tailcove.php';
    } finally {
        foreach ($env as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }

    expect(Flag::parse($config['mask_secrets'], true))->toBe($masking)
        ->and($config['secret_keys'])->toBe($keys);
})->with([
    'unset' => [[], true, []],
    'false' => [['TAILCOVE_MASK_SECRETS' => 'false'], false, []],
    'off' => [['TAILCOVE_MASK_SECRETS' => 'off'], false, []],
    'typo' => [['TAILCOVE_MASK_SECRETS' => 'nope'], true, []],
    'keys' => [['TAILCOVE_SECRET_KEYS' => 'customer_ssn, iban,'], true, ['customer_ssn', 'iban']],
]);
