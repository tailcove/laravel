<?php

namespace Tailcove\Laravel\Listeners;

use Illuminate\Database\Events\QueryExecuted;
use Tailcove\Laravel\Support\SafeLogger;

/**
 * Opt-in via tailcove.integrations.slow_queries — registered on DB::listen()
 * by TailcoveServiceProvider only when enabled, so hosts that don't want
 * this pay no overhead.
 *
 * Bindings are left out unless tailcove.integrations.slow_queries.bindings
 * is on: they hold the query's real values (emails, tokens, password
 * hashes). When they are sent, they still go through secret masking.
 */
final class LogSlowQueries
{
    public function __construct(
        private readonly int $thresholdMs,
        private readonly bool $includeBindings = false,
    ) {}

    public function __invoke(QueryExecuted $event): void
    {
        if ($event->time < $this->thresholdMs) {
            return;
        }

        $context = [
            'sql' => $event->sql,
            'time_ms' => $event->time,
            'connection' => $event->connectionName,
        ];

        if ($this->includeBindings) {
            $context['bindings'] = $event->bindings;
        }

        SafeLogger::log('warning', 'Slow query detected', $context);
    }
}
