<?php

use Illuminate\Support\Facades\Artisan;
use Tailcove\Laravel\Console\Http\Transport;
use Tailcove\Laravel\Console\Sleeper;
use Tailcove\Laravel\Tests\Support\FakeSleeper;
use Tailcove\Laravel\Tests\Support\FakeTransport;

beforeEach(function () {
    config([
        'tailcove.url' => 'https://tailcove.test',
        'tailcove.api_token' => '7|api-token',
        'tailcove.source' => null,
        'app.timezone' => 'UTC',
    ]);

    $this->transport = (new FakeTransport)->on('GET', '/api/v1/sources', FakeTransport::json(200, ['data' => [
        ['id' => 'src_shop', 'name' => 'shop-production'],
    ]]));
    $this->app->instance(Transport::class, $this->transport);
    $this->app->instance(Sleeper::class, new FakeSleeper);
});

/** @param  list<array<string, string>>  $lines newest first, as the Logs API answers */
function logsPage(array $lines, ?string $nextCursor = null): array
{
    return FakeTransport::json(200, ['data' => $lines, 'meta' => ['next_cursor' => $nextCursor]]);
}

function logLine(string $ts, string $level, string $message, string $host = 'web-1'): array
{
    return ['source_id' => 'src_shop', 'ts' => $ts, 'level' => $level, 'message' => $message, 'host' => $host];
}

it('prints the matching lines oldest first, with their time, level and host', function () {
    $this->transport->on('GET', '/api/v1/sources/src_shop/logs', logsPage([
        logLine('2026-11-30 10:00:05.200', 'error', 'Payment failed for order 881', 'web-2'),
        logLine('2026-11-30 10:00:01.000', 'info', 'Order placed'),
    ]));

    Artisan::call('tailcove:tail', ['--once' => true]);
    $output = Artisan::output();

    expect($output)->toContain('Following shop-production')
        ->toContain('10:00:01 INFO      web-1 Order placed')
        ->toContain('10:00:05 ERROR     web-2 Payment failed for order 881')
        ->and(strpos($output, 'Order placed'))->toBeLessThan(strpos($output, 'Payment failed'));

    $request = $this->transport->requestsTo('/api/v1/sources/src_shop/logs')[0];
    expect($request['headers']['Authorization'])->toBe('Bearer 7|api-token')
        ->and($request['query']['limit'])->toBe('500')
        ->and($request['query'])->not->toHaveKey('q')
        ->and($request['query']['from'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/');
});

it('turns the options into one search, like pail\'s filters', function () {
    $this->transport->on('GET', '/api/v1/sources/src_shop/logs', logsPage([]));

    Artisan::call('tailcove:tail', [
        '--once' => true,
        '--query' => 'status>=500 OR timeout',
        '--level' => 'ERROR',
        '--user' => '42',
        '--filter' => 'checkout "page"',
    ]);

    expect($this->transport->requestsTo('/api/v1/sources/src_shop/logs')[0]['query']['q'])
        ->toBe('(status>=500 OR timeout) level:error user_id:42 "checkout page"');
});

it('follows a source by name, and never prints a line twice across checks', function () {
    $this->transport
        ->on('GET', '/api/v1/sources', FakeTransport::json(200, ['data' => [
            ['id' => 'src_api', 'name' => 'api-production'],
            ['id' => 'src_shop', 'name' => 'shop-production'],
        ]]))
        ->on(
            'GET',
            '/api/v1/sources/src_shop/logs',
            // Lines from the last few seconds, as a live source returns them (older ones leave the window).
            logsPage([logLine(gmdate('Y-m-d H:i:s', time() - 2).'.000', 'info', 'first')]),
            logsPage([logLine(gmdate('Y-m-d H:i:s', time() - 1).'.000', 'info', 'second'), logLine(gmdate('Y-m-d H:i:s', time() - 2).'.000', 'info', 'first')]),
        );
    $this->app->instance(Sleeper::class, new FakeSleeper(20000));

    Artisan::call('tailcove:tail', ['source' => 'Shop-Production', '--timeout' => 1, '--since' => '5m']);
    $output = Artisan::output();

    expect(substr_count($output, ' first'))->toBe(1)
        ->and(substr_count($output, ' second'))->toBe(1)
        ->and(count($this->transport->requestsTo('/api/v1/sources/src_shop/logs')))->toBeGreaterThan(2);
});

it('says when more lines arrive than one check shows', function () {
    $this->transport->on('GET', '/api/v1/sources/src_shop/logs', logsPage([logLine('2026-11-30 10:00:01.000', 'info', 'busy')], 'next-page'));

    Artisan::call('tailcove:tail', ['--once' => true]);

    expect(Artisan::output())->toContain('showing the newest');
});

it('explains a token Tailcove does not accept', function (int $status, string $explanation) {
    $this->transport->on('GET', '/api/v1/sources', FakeTransport::json($status, ['error' => ['code' => 'x', 'message' => 'No.']]));

    expect(Artisan::call('tailcove:tail', ['--once' => true]))->toBe(1)
        ->and(Artisan::output())->toContain($explanation);
})->with([
    'missing or revoked' => [401, 'is missing, mistyped or revoked'],
    'without logs:read' => [403, 'needs the logs:read ability'],
]);

it('waits and asks again when Tailcove asks it to slow down', function () {
    $this->transport->on(
        'GET',
        '/api/v1/sources/src_shop/logs',
        FakeTransport::json(429, ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.']], ['retry-after' => '3']),
        logsPage([logLine('2026-11-30 10:00:01.000', 'info', 'after the wait')]),
    );
    $sleeper = new FakeSleeper;
    $this->app->instance(Sleeper::class, $sleeper);

    expect(Artisan::call('tailcove:tail', ['--once' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('after the wait')
        ->and($sleeper->sleeps)->toBe(1);
});

it('asks for an API token when there is none', function () {
    config(['tailcove.api_token' => null]);

    expect(Artisan::call('tailcove:tail', ['--once' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Set TAILCOVE_API_TOKEN');
});

it('asks which source to follow when the team has several and none is named', function () {
    $this->transport->on('GET', '/api/v1/sources', FakeTransport::json(200, ['data' => [
        ['id' => 'src_api', 'name' => 'api-production'],
        ['id' => 'src_shop', 'name' => 'shop-production'],
    ]]));

    expect(Artisan::call('tailcove:tail', ['--once' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Name the source to follow')->toContain('api-production, shop-production');
});

it('refuses a --since it cannot read', function () {
    expect(Artisan::call('tailcove:tail', ['--once' => true, '--since' => 'yesterday']))->toBe(1)
        ->and(Artisan::output())->toContain('--since takes');
});
