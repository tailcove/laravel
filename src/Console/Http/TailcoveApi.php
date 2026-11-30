<?php

namespace Tailcove\Laravel\Console\Http;

/**
 * The few Tailcove calls the console commands make: connecting a terminal (no token yet), reading sources and log lines
 * with an API token, and sending one log line to the ingest endpoint.
 */
final class TailcoveApi
{
    public function __construct(
        private readonly Transport $transport,
        private readonly string $url,
        private readonly ?string $apiToken = null,
        private readonly float $timeout = 10.0,
    ) {}

    public function withToken(?string $apiToken): self
    {
        return new self($this->transport, $this->url, $apiToken, $this->timeout);
    }

    /**
     * Starts connecting a terminal with the device flow (RFC 8628) every Tailcove command line uses; a person approves
     * it in the browser. `install` asks for a new Laravel source and a logs:read token.
     *
     * @param  array<string, ?string>  $client
     * @return array<string, mixed>
     */
    public function startConnection(array $client): array
    {
        return $this->request('POST', '/api/v1/cli/device', [], ['purpose' => 'install', 'client' => $client]);
    }

    /**
     * The tokens once a person has approved; an ApiException with `authorization_pending`, `slow_down`,
     * `access_denied` or `expired_token` otherwise.
     *
     * @return array<string, mixed>
     */
    public function collectConnection(string $deviceCode): array
    {
        return $this->request('POST', '/api/v1/cli/token', [], ['device_code' => $deviceCode]);
    }

    /** @return list<array<string, mixed>> */
    public function sources(): array
    {
        $data = $this->request('GET', '/api/v1/sources')['data'] ?? [];

        return is_array($data) ? array_values($data) : [];
    }

    /**
     * One page of a source's log lines, newest first.
     *
     * @param  array<string, string|int>  $query  q, from, to, limit, cursor
     * @return array{data: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function logs(string $sourceId, array $query): array
    {
        $response = $this->request('GET', '/api/v1/sources/'.rawurlencode($sourceId).'/logs', $query);
        $data = $response['data'] ?? [];
        $cursor = $response['meta']['next_cursor'] ?? null;

        return ['data' => is_array($data) ? array_values($data) : [], 'next_cursor' => is_string($cursor) ? $cursor : null];
    }

    /**
     * Sends log lines straight to an ingest endpoint with a source's ingest token.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function ingest(string $endpoint, string $ingestToken, array $lines): void
    {
        $response = $this->transport->send('POST', $endpoint, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$ingestToken,
        ], (string) json_encode($lines), $this->timeout);

        if ($response['status'] >= 300) {
            throw self::failure($response);
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $json = null): array
    {
        $url = rtrim($this->url, '/').$path;

        if ($method === 'GET' && $query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = ['Accept' => 'application/json'];

        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        if ($this->apiToken !== null && $this->apiToken !== '') {
            $headers['Authorization'] = 'Bearer '.$this->apiToken;
        }

        $response = $this->transport->send($method, $url, $headers, $json !== null ? (string) json_encode($json) : null, $this->timeout);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw self::failure($response);
        }

        $decoded = json_decode($response['body'], true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array{status: int, body: string, headers: array<string, string>}  $response */
    private static function failure(array $response): ApiException
    {
        $decoded = json_decode($response['body'], true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        // The API's `{"error": {"code", "message"}}`, or the device flow's flat `{"error": "...", "error_description"}`.
        $code = match (true) {
            is_string($error) => $error,
            is_array($error) && is_string($error['code'] ?? null) => $error['code'],
            default => null,
        };
        $message = match (true) {
            is_array($error) && is_string($error['message'] ?? null) => $error['message'],
            is_string($decoded['error_description'] ?? null) => $decoded['error_description'],
            is_string($decoded['message'] ?? null) => $decoded['message'],
            default => "Tailcove answered {$response['status']}.",
        };

        $retryAfter = isset($response['headers']['retry-after']) && is_numeric($response['headers']['retry-after'])
            ? (int) $response['headers']['retry-after']
            : null;

        return new ApiException($response['status'], $code, $message, $retryAfter);
    }
}
