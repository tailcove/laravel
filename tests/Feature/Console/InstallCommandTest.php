<?php

use Tailcove\Laravel\Console\Http\Transport;
use Tailcove\Laravel\Console\Sleeper;
use Tailcove\Laravel\Tests\Support\FakeSleeper;
use Tailcove\Laravel\Tests\Support\FakeTransport;

beforeEach(function () {
    $this->envDir = sys_get_temp_dir().'/tailcove-install-'.bin2hex(random_bytes(4));
    mkdir($this->envDir);
    file_put_contents($this->envDir.'/.env', "APP_NAME=Shop\nLOG_CHANNEL=stack\nLOG_STACK=single\nLOG_LEVEL=debug\n");
    $this->app->useEnvironmentPath($this->envDir);

    $this->transport = new FakeTransport;
    $this->app->instance(Transport::class, $this->transport);
    $this->app->instance(Sleeper::class, new FakeSleeper);
});

afterEach(function () {
    @unlink($this->envDir.'/.env');
    @rmdir($this->envDir);
});

function installEnv(): string
{
    return (string) file_get_contents(test()->envDir.'/.env');
}

/** @return array<string, mixed> what Tailcove hands the terminal once a person approves */
function approvedConnection(array $overrides = []): array
{
    return array_replace([
        'ingest_token' => 'ingest-token-123',
        'api_token' => '7|api-token-abc',
        'endpoint' => 'https://ingest.tailcove.dev/api/v1/logs',
        'url' => 'https://tailcove.dev',
        'source' => ['id' => 'src_01jbx5q8k7m3n2p4r6s8t0v1w3', 'name' => 'shop-development'],
        'team' => ['name' => 'Acme'],
        'tail_url' => 'https://tailcove.dev/sources/src_01jbx5q8k7m3n2p4r6s8t0v1w3/tail',
    ], $overrides);
}

function scriptConnection(FakeTransport $transport, array ...$collectAnswers): void
{
    $transport
        ->on('POST', '/api/v1/cli/device', FakeTransport::json(200, [
            'device_code' => str_repeat('d', 64),
            'user_code' => 'BCDF-GHJK',
            'verification_uri' => 'https://tailcove.dev/cli/activate',
            'verification_uri_complete' => 'https://tailcove.dev/cli/activate?code=BCDF-GHJK',
            'expires_in' => 600,
            'interval' => 2,
        ]))
        ->on('POST', '/api/v1/cli/token', ...$collectAnswers)
        ->on('POST', '/api/v1/logs', FakeTransport::json(202, ['accepted' => 1]));
}

it('connects in the browser, writes .env and sends a test line', function () {
    scriptConnection(
        $this->transport,
        FakeTransport::json(400, ['error' => 'authorization_pending', 'error_description' => 'Waiting.']),
        FakeTransport::json(200, approvedConnection()),
    );

    $this->artisan('tailcove:install', ['--no-browser' => true])
        ->expectsOutputToContain('check that it shows BCDF-GHJK:')
        ->expectsOutputToContain('  https://tailcove.dev/cli/activate?code=BCDF-GHJK')
        ->expectsOutputToContain('php artisan tailcove:tail')
        ->assertSuccessful();

    expect(installEnv())
        ->toContain("APP_NAME=Shop\n")
        ->toContain("LOG_STACK=single,tailcove\n")
        ->toContain("TAILCOVE_TOKEN=ingest-token-123\n")
        ->toContain("TAILCOVE_API_TOKEN=7|api-token-abc\n")
        ->toContain("TAILCOVE_SOURCE=src_01jbx5q8k7m3n2p4r6s8t0v1w3\n")
        ->not->toContain('TAILCOVE_ENDPOINT');

    $start = $this->transport->requestsTo('/api/v1/cli/device')[0];
    expect($start['url'])->toBe('https://tailcove.dev/api/v1/cli/device')
        ->and($start['body']['purpose'])->toBe('install')
        ->and($start['body']['client']['app'])->toBe(config('app.name'))
        ->and($start['body']['client'])->toHaveKeys(['environment', 'host', 'package'])
        ->and($start['body']['client']['unattended'] ?? null)->toBeNull();

    expect($this->transport->requestsTo('/api/v1/cli/token'))->toHaveCount(2)
        ->and($this->transport->requestsTo('/api/v1/cli/token')[0]['body'])->toBe(['device_code' => str_repeat('d', 64)]);

    $testLine = $this->transport->requestsTo('/api/v1/logs')[0];
    expect($testLine['url'])->toBe('https://ingest.tailcove.dev/api/v1/logs')
        ->and($testLine['headers']['Authorization'])->toBe('Bearer ingest-token-123')
        ->and($testLine['body'][0]['message'])->toBe('Tailcove is connected')
        ->and($testLine['body'][0]['level'])->toBe('info');
});

it('changes nothing when the connection is declined in the browser', function () {
    scriptConnection($this->transport, FakeTransport::json(400, ['error' => 'access_denied', 'error_description' => 'Declined.']));

    $this->artisan('tailcove:install', ['--no-browser' => true])
        ->expectsOutputToContain('declined in the browser')
        ->assertFailed();

    expect(installEnv())->not->toContain('TAILCOVE_')->toContain("LOG_STACK=single\n");
});

it('says so when the code expires', function () {
    scriptConnection($this->transport, FakeTransport::json(400, ['error' => 'expired_token', 'error_description' => 'Expired.']));

    $this->artisan('tailcove:install', ['--no-browser' => true])
        ->expectsOutputToContain('The code expired')
        ->assertFailed();
});

it('uses an ingest token given with --token, without the browser', function () {
    $this->transport->on('POST', '/api/v1/logs', FakeTransport::json(202, ['accepted' => 1]));

    $this->artisan('tailcove:install', ['--token' => 'given-token'])
        ->expectsOutputToContain('set TAILCOVE_API_TOKEN')
        ->assertSuccessful();

    expect(installEnv())->toContain("TAILCOVE_TOKEN=given-token\n")->not->toContain('TAILCOVE_API_TOKEN')
        ->and($this->transport->requestsTo('/api/v1/cli/device'))->toBe([])
        ->and($this->transport->requestsTo('/api/v1/logs')[0]['headers']['Authorization'])->toBe('Bearer given-token');
});

it('asks before replacing a token the app already has', function () {
    file_put_contents($this->envDir.'/.env', "TAILCOVE_TOKEN=old-token\nLOG_STACK=single\n");

    $this->artisan('tailcove:install', ['--token' => 'new-token'])
        ->expectsConfirmation('This app already has a TAILCOVE_TOKEN. Replace it?', 'no')
        ->assertFailed();

    expect(installEnv())->toContain("TAILCOVE_TOKEN=old-token\n");

    $this->transport->on('POST', '/api/v1/logs', FakeTransport::json(202, ['accepted' => 1]));
    $this->artisan('tailcove:install', ['--token' => 'new-token', '--force' => true])->assertSuccessful();

    expect(installEnv())->toContain("TAILCOVE_TOKEN=new-token\n")->not->toContain('old-token');
});

it('leaves the log channel alone when the app does not log through the stack', function () {
    file_put_contents($this->envDir.'/.env', "LOG_CHANNEL=daily\n");
    $this->transport->on('POST', '/api/v1/logs', FakeTransport::json(202, ['accepted' => 1]));

    $this->artisan('tailcove:install', ['--token' => 'given-token'])
        ->expectsOutputToContain('LOG_CHANNEL is daily')
        ->assertSuccessful();

    expect(installEnv())->not->toContain('LOG_STACK');
});

it('keeps tailcove once in LOG_STACK and writes a self-hosted endpoint', function () {
    file_put_contents($this->envDir.'/.env', "LOG_STACK=daily,tailcove\n");
    scriptConnection($this->transport, FakeTransport::json(200, approvedConnection(['endpoint' => 'https://logs.example.com/api/v1/logs'])));
    $this->transport->on('POST', '/api/v1/logs', FakeTransport::json(202, ['accepted' => 1]));

    $this->artisan('tailcove:install', ['--no-browser' => true, '--url' => 'https://logs.example.com'])->assertSuccessful();

    expect(installEnv())
        ->toContain("LOG_STACK=daily,tailcove\n")
        ->toContain("TAILCOVE_ENDPOINT=https://logs.example.com/api/v1/logs\n")
        ->toContain("TAILCOVE_URL=https://logs.example.com\n")
        ->and($this->transport->requestsTo('/api/v1/cli/device')[0]['url'])->toBe('https://logs.example.com/api/v1/cli/device');
});

it('reports a test line the ingest endpoint refused, and keeps what it wrote', function () {
    scriptConnection($this->transport, FakeTransport::json(200, approvedConnection()));
    $this->transport->on('POST', '/api/v1/logs', FakeTransport::json(401, ['message' => 'Unauthenticated.']));

    $this->artisan('tailcove:install', ['--no-browser' => true])
        ->expectsOutputToContain('the ingest token was not accepted')
        ->assertSuccessful();

    expect(installEnv())->toContain('TAILCOVE_TOKEN=ingest-token-123');
});

it('waits longer when told to slow down, then collects', function () {
    scriptConnection(
        $this->transport,
        FakeTransport::json(400, ['error' => 'slow_down', 'error_description' => 'Polling too fast.', 'interval' => 7]),
        FakeTransport::json(200, approvedConnection()),
    );
    $sleeper = new FakeSleeper;
    $this->app->instance(Sleeper::class, $sleeper);

    $this->artisan('tailcove:install', ['--no-browser' => true])->assertSuccessful();

    expect($this->transport->requestsTo('/api/v1/cli/token'))->toHaveCount(2)
        ->and($sleeper->slept)->toBe([2, 7]);
});

it('runs for a coding agent without questions or progress dots, and ends with one plain line', function () {
    scriptConnection(
        $this->transport,
        FakeTransport::json(400, ['error' => 'authorization_pending', 'error_description' => 'Waiting.']),
        FakeTransport::json(200, approvedConnection()),
    );

    $this->artisan('tailcove:install', ['--no-browser' => true, '--no-interaction' => true])
        ->expectsOutputToContain('https://tailcove.dev/cli/activate?code=BCDF-GHJK')
        ->expectsOutputToContain('Waiting up to 10 minutes for a person to approve it in the browser.')
        ->expectsOutputToContain('Approved.')
        ->expectsOutputToContain('Tailcove: connected to shop-development. .env updated. Test line sent.')
        ->doesntExpectOutputToContain('Waiting for you to approve it in the browser')
        ->assertSuccessful();

    expect(installEnv())->toContain("TAILCOVE_TOKEN=ingest-token-123\n")
        ->and($this->transport->requestsTo('/api/v1/cli/device')[0]['body']['client']['unattended'])->toBe('yes');
});

it('treats an app that is already connected as done when an agent runs it again', function () {
    file_put_contents($this->envDir.'/.env', "TAILCOVE_TOKEN=old-token\nLOG_STACK=single,tailcove\n");

    $this->artisan('tailcove:install', ['--no-interaction' => true])
        ->expectsOutputToContain('Tailcove: already connected (TAILCOVE_TOKEN is set in .env). Nothing changed')
        ->assertSuccessful();

    expect(installEnv())->toContain("TAILCOVE_TOKEN=old-token\n")
        ->and($this->transport->requestsTo('/api/v1/cli/device'))->toBe([]);
});

it('stops waiting after --wait seconds and changes nothing', function () {
    $this->app->instance(Sleeper::class, new FakeSleeper(50_000));
    scriptConnection($this->transport, FakeTransport::json(400, ['error' => 'authorization_pending', 'error_description' => 'Waiting.']));

    $this->artisan('tailcove:install', ['--no-browser' => true, '--no-interaction' => true, '--wait' => 1])
        ->expectsOutputToContain('Waiting up to 1 second for')
        ->expectsOutputToContain('Not approved within 1 second.')
        ->expectsOutputToContain('Tailcove: not connected. Nothing was changed.')
        ->assertFailed();

    expect(installEnv())->not->toContain('TAILCOVE_');
});
