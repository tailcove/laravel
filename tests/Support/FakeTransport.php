<?php

namespace Tailcove\Laravel\Tests\Support;

use RuntimeException;
use Tailcove\Laravel\Console\Http\Transport;

/**
 * Answers the console commands' requests from a script: per method and path, a queue of answers whose last one repeats.
 * Every request is recorded.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, path: string, query: array<string, string>, headers: array<string, string>, body: mixed}> */
    public array $requests = [];

    /** @var array<string, list<array{status: int, body: string, headers: array<string, string>}>> */
    private array $routes = [];

    /** @param  array{status: int, body: string, headers: array<string, string>}  ...$responses */
    public function on(string $method, string $path, array ...$responses): self
    {
        $this->routes[$method.' '.$path] = array_values($responses);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public static function json(int $status, array $body, array $headers = []): array
    {
        return ['status' => $status, 'body' => (string) json_encode($body), 'headers' => $headers];
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $query);

        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'path' => $path,
            'query' => $query,
            'headers' => $headers,
            'body' => $body !== null ? json_decode($body, true) : null,
        ];

        $key = $method.' '.$path;

        if (! isset($this->routes[$key]) || $this->routes[$key] === []) {
            throw new RuntimeException("No answer scripted for {$key}");
        }

        return count($this->routes[$key]) > 1 ? array_shift($this->routes[$key]) : $this->routes[$key][0];
    }

    /** @return list<array{method: string, url: string, path: string, query: array<string, string>, headers: array<string, string>, body: mixed}> */
    public function requestsTo(string $path): array
    {
        return array_values(array_filter($this->requests, static fn (array $request): bool => $request['path'] === $path));
    }
}
