<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Tailcove\Laravel\Listeners\LogSlowQueries;
use Tailcove\Laravel\TailcoveServiceProvider;

beforeEach(function () {
    config(['logging.channels.tailcove' => [
        'driver' => 'tailcove',
        'level' => 'debug',
    ]]);
    config([
        'tailcove.endpoint' => $this->endpoint,
        'tailcove.token' => null,
        'tailcove.batch_size' => 1,
    ]);
});

function tailcoveTestConnection(string $name = 'mysql'): object
{
    return new class($name)
    {
        public function __construct(private readonly string $name) {}

        public function getName(): string
        {
            return $this->name;
        }
    };
}

it('logs queries at or above the threshold', function () {
    $event = new QueryExecuted('select * from users', [], 620.5, tailcoveTestConnection());

    (new LogSlowQueries(500))($event);

    $request = acceptOneRequest($this->socket);

    expect($request)->toContain('Slow query detected')
        ->and($request)->toContain('"time_ms":620.5');
});

it('ignores queries under the threshold', function () {
    $event = new QueryExecuted('select 1', [], 10.0, tailcoveTestConnection());

    (new LogSlowQueries(500))($event);

    $request = acceptOneRequest($this->socket, 0.3);

    expect($request)->toBe('');
});

it('leaves the bindings out by default', function () {
    $event = new QueryExecuted('select * from users where email = ?', ['ada@example.com'], 620.5, tailcoveTestConnection());

    (new LogSlowQueries(500))($event);

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['context'])->not->toHaveKey('bindings')
        ->and($entry['context']['sql'])->toBe('select * from users where email = ?');
});

it('sends masked bindings when they are turned on', function () {
    $event = new QueryExecuted(
        'update users set remember_token = ? where email = ?',
        ['remember_token=abc123', 'ada@example.com', 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.c2lnbmF0dXJl'],
        620.5,
        tailcoveTestConnection(),
    );

    (new LogSlowQueries(500, includeBindings: true))($event);

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['context']['bindings'])->toBe(['remember_token=[redacted]', 'ada@example.com', '[key]']);
});

it('reads the bindings setting strictly when registering the listener', function (mixed $value, bool $sent) {
    config([
        'tailcove.integrations.slow_queries.enabled' => true,
        'tailcove.integrations.slow_queries.threshold_ms' => 500,
        'tailcove.integrations.slow_queries.bindings' => $value,
    ]);

    (new TailcoveServiceProvider(app()))->boot();

    Event::dispatch(new QueryExecuted('select * from users where email = ?', ['ada@example.com'], 620.5, tailcoveTestConnection()));

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect(array_key_exists('bindings', $entry['context']))->toBe($sent);
})->with([
    'default' => [false, false],
    'typo' => ['ture', false],
    'empty' => ['', false],
    'true' => ['true', true],
    'on' => ['on', true],
    'bool true' => [true, true],
]);
