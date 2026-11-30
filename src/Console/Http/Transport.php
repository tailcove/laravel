<?php

namespace Tailcove\Laravel\Console\Http;

/**
 * Sends one HTTP request for the console commands. Bound in the container so tests can answer without a network.
 */
interface Transport
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     *
     * @throws \RuntimeException when no answer arrives (DNS, connection, timeout)
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array;
}
