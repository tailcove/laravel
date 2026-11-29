<?php

use Monolog\Level;
use Monolog\LogRecord;
use Tailcove\Laravel\Tailcove;
use Tailcove\Laravel\TailcoveHandler;

afterEach(function () {
    Tailcove::beforeSend(null);
});

function maskingHandler(string $endpoint, bool $maskSecrets = true, array $secretKeys = []): TailcoveHandler
{
    return new TailcoveHandler(
        endpoint: $endpoint,
        token: null,
        batchSize: 50,
        batchSeconds: 100,
        dispatch: 'shutdown',
        queueConnection: null,
        httpTimeout: 1.0,
        maskSecrets: $maskSecrets,
        secretKeys: $secretKeys,
    );
}

it('masks the message, context and extra fields before buffering', function () {
    $handler = maskingHandler($this->endpoint);

    $handler->handle(new LogRecord(
        datetime: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        channel: 'test',
        level: Level::Error,
        message: 'GET /login?token=abc123',
        context: ['request' => ['headers' => ['Authorization' => 'Bearer abc', 'Accept' => 'json']], 'max_tokens' => 300],
        extra: ['session_id' => 'visit-1', 'api_token' => 'abc', 'request_id' => 'req-1'],
    ));
    $handler->flush();

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['message'])->toBe('GET /login?token=[redacted]')
        ->and($entry['context'])->toBe([
            'session_id' => 'visit-1',
            'api_token' => '[redacted]',
            'request_id' => 'req-1',
            'request' => ['headers' => ['Authorization' => '[redacted]', 'Accept' => 'json']],
            'max_tokens' => 300,
        ]);
});

it('leaves the fields the package generates alone, unless the app sets them', function () {
    $handler = maskingHandler($this->endpoint);

    $handler->handle(new LogRecord(
        datetime: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        channel: 'test',
        level: Level::Error,
        message: 'hello',
        context: ['user_id' => 'token=abc'],
        extra: ['request_id' => 'token=abc', 'hostname' => 'web-1', 'user_id' => 7, 'trace' => 'token=abc'],
    ));
    $handler->flush();

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['context'])->toBe([
        'request_id' => 'token=abc',
        'hostname' => 'web-1',
        'user_id' => 'token=[redacted]',
        'trace' => 'token=[redacted]',
    ]);
});

it('masks the text of a logged exception', function () {
    $handler = maskingHandler($this->endpoint);

    $handler->handle(record('login failed', ['exception' => new RuntimeException('bad key sk_live_51Hx2abcDEF123ghiJKL')]));
    $handler->flush();

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['context']['exception']['message'])->toBe('bad key [key]');
});

it('sends everything unchanged when masking is off', function () {
    $handler = maskingHandler($this->endpoint, maskSecrets: false);

    $handler->handle(record('GET /login?token=abc123', ['password' => 'hunter2']));
    $handler->flush();

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['message'])->toBe('GET /login?token=abc123')
        ->and($entry['context'])->toBe(['password' => 'hunter2']);
});

it('masks extra secret keys', function () {
    $handler = maskingHandler($this->endpoint, secretKeys: ['customer_ssn']);

    $handler->handle(record('customer_ssn=123-45-6789', ['customer_ssn' => '123-45-6789', 'plan' => 'pro']));
    $handler->flush();

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['message'])->toBe('customer_ssn=[redacted]')
        ->and($entry['context'])->toBe(['customer_ssn' => '[redacted]', 'plan' => 'pro']);
});

it('lets the beforeSend hook change an entry after masking', function () {
    $seen = null;

    Tailcove::beforeSend(function (array $entry) use (&$seen) {
        $seen = $entry['message'];
        $entry['context']['region'] = 'eu';

        return $entry;
    });

    $handler = maskingHandler($this->endpoint);
    $handler->handle(record('password=hunter2'));
    $handler->flush();

    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($seen)->toBe('password=[redacted]')
        ->and($entry['context'])->toBe(['region' => 'eu']);
});

it('drops an entry when the beforeSend hook returns null', function () {
    Tailcove::beforeSend(fn (array $entry) => str_contains($entry['message'], 'health') ? null : $entry);

    $handler = maskingHandler($this->endpoint);
    $handler->handle(record('GET /health'));
    $handler->handle(record('GET /orders'));
    $handler->flush();

    $payload = tailcovePayload(acceptOneRequest($this->socket));

    expect($payload)->toHaveCount(1)
        ->and($payload[0]['message'])->toBe('GET /orders');
});

it('runs the beforeSend hook when masking is off', function () {
    Tailcove::beforeSend(fn (array $entry) => $entry['message'] === 'dropped' ? null : $entry);

    $handler = maskingHandler($this->endpoint, maskSecrets: false);
    $handler->handle(record('dropped'));
    $handler->handle(record('password=hunter2'));
    $handler->flush();

    $payload = tailcovePayload(acceptOneRequest($this->socket));

    expect($payload)->toHaveCount(1)
        ->and($payload[0]['message'])->toBe('password=hunter2');
});

it('sends the masked entry when the beforeSend hook throws', function () {
    Tailcove::beforeSend(function (array $entry): array {
        throw new RuntimeException('hook broke');
    });

    $handler = maskingHandler($this->endpoint);

    $log = captureErrorLog(function () use ($handler) {
        expect(fn () => $handler->handle(record('password=hunter2')))->not->toThrow(Throwable::class);
    });

    $handler->flush();
    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['message'])->toBe('password=[redacted]')
        ->and($log)->toContain('beforeSend hook failed')
        ->and($log)->toContain('hook broke');
});

it('sends the masked entry when the beforeSend hook returns something odd', function () {
    Tailcove::beforeSend(fn (array $entry) => 'not an entry');

    $handler = maskingHandler($this->endpoint);

    $log = captureErrorLog(fn () => $handler->handle(record('password=hunter2')));

    $handler->flush();
    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['message'])->toBe('password=[redacted]')
        ->and($log)->toContain('beforeSend hook failed')
        ->and($log)->toContain('returned string');
});

it('sends a placeholder instead of the raw entry when masking fails', function () {
    // Monolog renders it with __toString(), but encoding its fields throws.
    $broken = new class
    {
        public object $inner;

        public function __construct()
        {
            $this->inner = new class implements JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    throw new RuntimeException('cannot encode');
                }
            };
        }

        public function __toString(): string
        {
            return 'broken';
        }
    };

    $handler = maskingHandler($this->endpoint);

    $log = captureErrorLog(fn () => $handler->handle(record('password=hunter2', ['thing' => $broken, 'token' => 'abc'])));

    $handler->flush();
    $entry = tailcovePayload(acceptOneRequest($this->socket))[0];

    expect($entry['message'])->toBe('[redacted: masking failed]')
        ->and($entry['context'])->toBe([])
        ->and($log)->toContain('secret masking failed');
});
