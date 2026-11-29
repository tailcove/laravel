<?php

namespace Tailcove\Laravel;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
use Tailcove\Laravel\Jobs\SendLogBatch;
use Tailcove\Laravel\Support\SecretMasker;
use Throwable;
use WeakMap;

/**
 * Batches log records and sends them to a Tailcove source's ingest
 * endpoint — up to `batch_size` lines or `batch_seconds`, whichever comes
 * first. Secrets are masked before a record is buffered, so they never
 * leave the process. Never lets a logging failure propagate into the host
 * app: every failure is swallowed and falls back to PHP's own error_log().
 */
class TailcoveHandler extends AbstractProcessingHandler
{
    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private ?float $batchStartedAt = null;

    private bool $shutdownRegistered = false;

    private readonly ?SecretMasker $masker;

    /**
     * Every live handler, so long-running processes (queue workers, Octane)
     * can flush them all after each unit of work without knowing which log
     * channels or stacks they belong to.
     *
     * @var WeakMap<self, true>|null
     */
    private static ?WeakMap $instances = null;

    /**
     * @param  int|string|Level  $level
     * @param  iterable<mixed>  $secretKeys  extra key names to mask, on top of the built-in list
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly ?string $token,
        private readonly int $batchSize = 50,
        private readonly float $batchSeconds = 2.0,
        private readonly string $dispatch = 'shutdown',
        private readonly ?string $queueConnection = null,
        private readonly float $httpTimeout = 2.0,
        $level = Level::Debug,
        bool $bubble = true,
        bool $maskSecrets = true,
        iterable $secretKeys = [],
    ) {
        parent::__construct($level, $bubble);

        $this->masker = $maskSecrets ? new SecretMasker($secretKeys) : null;

        self::$instances ??= new WeakMap;
        self::$instances[$this] = true;
    }

    /**
     * Flushes every live handler's buffer. Called after each queue job and
     * each Octane request, task or tick, where the process never reaches
     * the shutdown flush between units of work. Never throws.
     */
    public static function flushAll(): void
    {
        if (self::$instances === null) {
            return;
        }

        foreach (self::$instances as $handler => $_) {
            try {
                $handler->flush();
            } catch (Throwable $e) {
                error_log('[tailcove] failed to flush log buffer: '.$e->getMessage());
            }
        }
    }

    protected function write(LogRecord $record): void
    {
        try {
            $this->flushIfBatchExpired();

            $entry = self::applyBeforeSend($this->mask($record, $this->normalize($record)));

            if ($entry === null) {
                return;
            }

            $this->buffer[] = $entry;
            $this->batchStartedAt ??= microtime(true);
            $this->registerShutdownFlush();

            if (count($this->buffer) >= $this->batchSize) {
                $this->flush();
            }
        } catch (Throwable $e) {
            $this->fallback($e, $record);
        }
    }

    /**
     * Sends whatever is buffered right now, regardless of size or age.
     * Safe to call directly (e.g. before a worker process exits).
     */
    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $batch = $this->buffer;
        $this->buffer = [];
        $this->batchStartedAt = null;

        try {
            if ($this->dispatch === 'queue') {
                SendLogBatch::dispatch($this->endpoint, $this->token, $batch, $this->httpTimeout)
                    ->onConnection($this->queueConnection);

                return;
            }

            self::send($this->endpoint, $this->token, $batch, $this->httpTimeout);
        } catch (Throwable $e) {
            error_log('[tailcove] failed to send log batch: '.$e->getMessage());
        }
    }

    /**
     * @param  list<array<string, mixed>>  $batch
     *
     * @throws RuntimeException when the request fails or the endpoint
     *                          responds with a non-2xx status — callers
     *                          (flush() in shutdown mode, the queued job in
     *                          queue mode) are responsible for deciding what
     *                          to do with that: swallow it, or let the
     *                          queue's own retry/backoff handle it.
     */
    public static function send(string $endpoint, ?string $token, array $batch, float $timeout): void
    {
        $body = json_encode($batch);

        if ($body === false) {
            return;
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_filter([
                'Content-Type: application/json',
                $token !== null ? "Authorization: Bearer {$token}" : null,
            ]),
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_RETURNTRANSFER => true,
        ]);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $errorMessage = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        self::assertDelivered($errno, $errorMessage, $status);
    }

    /**
     * Classifies a completed curl attempt as delivered or failed. Split out
     * from send() so the failure logic (what counts as "failed") is
     * unit-testable without standing up a live socket for every case.
     */
    public static function assertDelivered(int $errno, string $errorMessage, int $status): void
    {
        if ($errno !== 0) {
            throw new RuntimeException("tailcove: request to ingest endpoint failed ({$errorMessage})");
        }

        if ($status >= 300) {
            throw new RuntimeException("tailcove: ingest endpoint responded with status {$status}");
        }
    }

    private function flushIfBatchExpired(): void
    {
        if ($this->batchStartedAt === null) {
            return;
        }

        if ((microtime(true) - $this->batchStartedAt) >= $this->batchSeconds) {
            $this->flush();
        }
    }

    private function registerShutdownFlush(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;

        register_shutdown_function(function (): void {
            $this->flush();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(LogRecord $record): array
    {
        // $record->extra carries the automatic enrichment added by
        // ContextProcessor (environment, hostname, user_id, request_id);
        // folded into context so it lands in the ingest payload. Explicit
        // context keys win on collision.
        return [
            'message' => $record->message,
            'level' => strtolower($record->level->getName()),
            'context' => array_merge($record->extra, $record->context),
            'host' => gethostname() ?: '',
            'ts' => $record->datetime->format('Y-m-d\TH:i:s.vP'),
        ];
    }

    /**
     * Masks the message and everything the app passed in: the context (with
     * the rendered exception) and any `extra` fields from its own
     * processors. The fields ContextProcessor generates are left alone. If
     * masking itself fails, the entry goes out with a placeholder message
     * and no context rather than unmasked.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function mask(LogRecord $record, array $entry): array
    {
        if ($this->masker === null) {
            return $entry;
        }

        try {
            $entry['message'] = $this->masker->maskText($entry['message']);

            // A generated field the app's context overrides came from the app, so it's masked like the rest.
            $generated = array_diff_key(
                array_intersect_key($record->extra, array_flip(ContextProcessor::GENERATED_FIELDS)),
                $record->context,
            );
            $masked = $this->masker->maskContext(array_diff_key($entry['context'], $generated));

            foreach ($entry['context'] as $key => $value) {
                $entry['context'][$key] = array_key_exists($key, $generated) ? $value : $masked[$key];
            }
        } catch (Throwable $e) {
            error_log('[tailcove] secret masking failed: '.$e->getMessage());

            $entry['message'] = '[redacted: masking failed]';
            $entry['context'] = [];
        }

        return $entry;
    }

    /**
     * Runs the Tailcove::beforeSend() hook. Only null drops the entry. A
     * hook that throws, or returns anything other than an array or null, is
     * treated as failed: the error is reported and the masked entry goes out
     * as it was.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private static function applyBeforeSend(array $entry): ?array
    {
        $hook = Tailcove::beforeSendHook();

        if ($hook === null) {
            return $entry;
        }

        try {
            $result = $hook($entry);
        } catch (Throwable $e) {
            error_log('[tailcove] beforeSend hook failed, sending the entry unchanged: '.$e->getMessage());

            return $entry;
        }

        if ($result === null || is_array($result)) {
            return $result;
        }

        error_log('[tailcove] beforeSend hook failed, sending the entry unchanged: it returned '.get_debug_type($result).', not an array or null');

        return $entry;
    }

    private function fallback(Throwable $exception, LogRecord $record): void
    {
        $message = $record->message;

        try {
            $message = $this->masker?->maskText($message) ?? $message;
        } catch (Throwable) {
            $message = '[redacted: masking failed]';
        }

        error_log(sprintf(
            '[tailcove] handler failure, falling back to error_log: %s | original message: %s',
            $exception->getMessage(),
            $message,
        ));
    }
}
