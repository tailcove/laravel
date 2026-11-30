<?php

namespace Tailcove\Laravel\Console\Http;

use RuntimeException;

/**
 * Tailcove answered with an error: the HTTP status, the error code from the body when there is one
 * (`authorization_pending`, `rate_limited`...) and, for a 429, how long to wait.
 */
final class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly ?string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
