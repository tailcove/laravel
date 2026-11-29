<?php

namespace Tailcove\Laravel;

use Closure;

/**
 * Runtime hooks that can't live in config/tailcove.php, since a cached
 * config can't hold a closure. Register them from a service provider's
 * boot() method.
 */
final class Tailcove
{
    private static ?Closure $beforeSend = null;

    /**
     * Runs on every log entry after secret masking and before it's buffered.
     * The callback gets the entry (message, level, context, host, ts) and
     * returns it, changed or not, or null to drop it. If the callback
     * throws or returns anything else, the error goes to error_log() and the
     * masked entry is sent as it was. Pass null to remove the hook.
     *
     * @param  (callable(array<string, mixed>): (array<string, mixed>|null))|null  $callback
     */
    public static function beforeSend(?callable $callback): void
    {
        self::$beforeSend = $callback === null ? null : Closure::fromCallable($callback);
    }

    /**
     * The registered hook, if any.
     */
    public static function beforeSendHook(): ?Closure
    {
        return self::$beforeSend;
    }
}
