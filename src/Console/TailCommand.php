<?php

namespace Tailcove\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Tailcove\Laravel\Console\Http\ApiException;
use Tailcove\Laravel\Console\Http\TailcoveApi;
use Tailcove\Laravel\Console\Http\Transport;
use Throwable;

/**
 * Follows a source's log lines from Tailcove in the terminal, every server and worker at once: what `php artisan pail`
 * does for the machine it runs on. It asks the Logs API every few seconds for the lines since the last answer (with a
 * short overlap for lines that reach Tailcove late, never printing one twice) and prints them oldest first.
 */
final class TailCommand extends Command
{
    /** Each window starts this much before the last one ended, for lines that are stored a little after they are logged. */
    private const OVERLAP_SECONDS = 15;

    /** The most lines one request returns. */
    private const PAGE = 500;

    private const LEVEL_STYLES = [
        'debug' => 'fg=gray',
        'info' => 'fg=blue',
        'notice' => 'fg=cyan',
        'warning' => 'fg=yellow',
        'error' => 'fg=red',
        'critical' => 'fg=white;bg=red',
        'alert' => 'fg=white;bg=red',
        'emergency' => 'fg=white;bg=red',
    ];

    protected $signature = 'tailcove:tail
        {source? : The source id (src_...) or name; TAILCOVE_SOURCE by default}
        {--query= : Only lines matching this search, in Tailcove\'s query language}
        {--filter= : Only lines whose message contains this text}
        {--level= : Only lines at this level}
        {--user= : Only lines logged for this user id}
        {--since=1m : Start this far back: 30s, 5m, 1h}
        {--interval=2 : Seconds between checks}
        {--timeout=3600 : Stop after this many seconds}
        {--once : Print what matches and stop instead of following}';

    protected $description = 'Follow your app\'s logs from Tailcove in the terminal, from every server at once';

    /** @var array<string, int> line key => unix time of the line, for the lines already printed */
    private array $seen = [];

    private bool $warnedTruncated = false;

    public function handle(Transport $transport, Sleeper $sleeper): int
    {
        $token = (string) config('tailcove.api_token');

        if ($token === '') {
            $this->error('Set TAILCOVE_API_TOKEN to an API token with logs:read. php artisan tailcove:install makes one.');

            return self::FAILURE;
        }

        $since = self::seconds((string) $this->option('since'));

        if ($since === null) {
            $this->error('--since takes a number of seconds, minutes or hours, like 30s, 5m or 1h.');

            return self::FAILURE;
        }

        $api = new TailcoveApi($transport, rtrim((string) (config('tailcove.url') ?: 'https://tailcove.dev'), '/'), $token);

        try {
            $source = $this->resolveSource($api);
        } catch (ApiException $e) {
            $this->error(self::explain($e));

            return self::FAILURE;
        }

        if ($source === null) {
            return self::FAILURE;
        }

        $query = $this->query();
        $this->line(sprintf(
            '  Following <options=bold>%s</>%s.%s',
            OutputFormatter::escape($source['name']),
            $query !== '' ? ' for '.OutputFormatter::escape($query) : '',
            $this->option('once') ? '' : ' Press Ctrl+C to stop.',
        ));
        $this->newLine();

        $interval = max(1, (int) $this->option('interval'));
        $deadline = time() + max(0, (int) $this->option('timeout'));
        $from = Carbon::now('UTC')->subSeconds($since);

        while (true) {
            $to = Carbon::now('UTC');

            try {
                $this->printNewLines($api, $source['id'], $query, $from, $to);
                $from = $to->copy()->subSeconds(self::OVERLAP_SECONDS);
                $this->forgetBefore($from);
            } catch (ApiException $e) {
                if ($e->status !== 429) {
                    $this->error(self::explain($e));

                    return self::FAILURE;
                }

                // Rate limited: wait as long as Tailcove asks, then ask again (with --once too).
                $sleeper->sleep(max($interval, $e->retryAfter ?? $interval));

                if (time() >= $deadline) {
                    return self::SUCCESS;
                }

                continue;
            } catch (Throwable $e) {
                $this->components->warn('Could not reach Tailcove ('.$e->getMessage().'). Trying again.');
            }

            if ($this->option('once') || time() >= $deadline) {
                return self::SUCCESS;
            }

            $sleeper->sleep($interval);
        }
    }

    private function printNewLines(TailcoveApi $api, string $sourceId, string $query, Carbon $from, Carbon $to): void
    {
        $page = $api->logs($sourceId, array_filter([
            'q' => $query,
            'from' => $from->format('Y-m-d\TH:i:s.v\Z'),
            'to' => $to->format('Y-m-d\TH:i:s.v\Z'),
            'limit' => self::PAGE,
        ], static fn ($value): bool => $value !== ''));

        if ($page['next_cursor'] !== null && ! $this->warnedTruncated) {
            $this->warnedTruncated = true;
            $this->components->warn('More lines arrive than one check can show: showing the newest. Narrow it with --query or --level.');
        }

        foreach (array_reverse($page['data']) as $line) {
            $key = implode("\0", [$line['ts'] ?? '', $line['host'] ?? '', $line['level'] ?? '', $line['message'] ?? '']);

            if (isset($this->seen[$key])) {
                continue;
            }

            $this->seen[$key] = self::timestamp((string) ($line['ts'] ?? ''))?->getTimestamp() ?? time();
            $this->printLine($line);
        }
    }

    /** @param  array<string, mixed>  $line */
    private function printLine(array $line): void
    {
        $time = self::timestamp((string) ($line['ts'] ?? ''));
        $level = strtolower((string) ($line['level'] ?? 'info'));
        $style = self::LEVEL_STYLES[$level] ?? 'fg=default';
        $host = (string) ($line['host'] ?? '');

        $this->line(sprintf(
            '<fg=gray>%s</> <%s>%s</> %s%s',
            $time?->setTimezone((string) (config('app.timezone') ?: 'UTC'))->format('H:i:s') ?? '--:--:--',
            $style,
            str_pad(strtoupper($level), 9),
            $host !== '' ? '<fg=gray>'.OutputFormatter::escape($host).'</> ' : '',
            OutputFormatter::escape((string) ($line['message'] ?? '')),
        ));
    }

    /** Lines older than the next window cannot come back, so they no longer need remembering. */
    private function forgetBefore(Carbon $from): void
    {
        $cutoff = $from->getTimestamp() - 1;

        $this->seen = array_filter($this->seen, static fn (int $time): bool => $time >= $cutoff);
    }

    /**
     * The source to follow: the argument or TAILCOVE_SOURCE, by id or by name, or the team's only source.
     *
     * @return array{id: string, name: string}|null
     */
    private function resolveSource(TailcoveApi $api): ?array
    {
        $wanted = $this->argument('source') ?: config('tailcove.source');
        $sources = $api->sources();

        foreach ($sources as $source) {
            if (is_string($wanted) && $wanted !== '' && (($source['id'] ?? null) === $wanted || strcasecmp((string) ($source['name'] ?? ''), $wanted) === 0)) {
                return ['id' => (string) $source['id'], 'name' => (string) $source['name']];
            }
        }

        if ((! is_string($wanted) || $wanted === '') && count($sources) === 1) {
            return ['id' => (string) $sources[0]['id'], 'name' => (string) $sources[0]['name']];
        }

        $names = implode(', ', array_map(static fn (array $source): string => (string) ($source['name'] ?? ''), $sources));

        $this->error(is_string($wanted) && $wanted !== ''
            ? "This token's team has no source {$wanted}.".($names !== '' ? " Its sources: {$names}." : '')
            : "Name the source to follow: php artisan tailcove:tail <name>. Its sources: {$names}.");

        return null;
    }

    /** The options as one query: --query, then the level, the user and the text, all required. */
    private function query(): string
    {
        $parts = [];
        $search = trim((string) $this->option('query'));
        $level = trim((string) $this->option('level'));
        $user = trim((string) $this->option('user'));
        $filter = trim(str_replace('"', '', (string) $this->option('filter')));

        if ($level !== '') {
            $parts[] = 'level:'.strtolower($level);
        }

        if ($user !== '') {
            $parts[] = 'user_id:'.(preg_match('/\s/', $user) === 1 ? '"'.str_replace('"', '', $user).'"' : $user);
        }

        if ($filter !== '') {
            $parts[] = '"'.$filter.'"';
        }

        if ($search !== '') {
            array_unshift($parts, $parts === [] ? $search : '('.$search.')');
        }

        return implode(' ', $parts);
    }

    private static function explain(ApiException $e): string
    {
        return match ($e->status) {
            401 => 'Tailcove did not accept TAILCOVE_API_TOKEN: it is missing, mistyped or revoked.',
            403 => 'TAILCOVE_API_TOKEN cannot read logs: it needs the logs:read ability.',
            404 => 'That source does not exist for this token\'s team.',
            422 => 'Tailcove refused the search: '.$e->getMessage(),
            default => $e->getMessage(),
        };
    }

    /** `30s`, `5m`, `1h` or a plain number of seconds. */
    private static function seconds(string $value): ?int
    {
        if (preg_match('/\A\s*(\d+)\s*([smh]?)\s*\z/i', $value, $match) !== 1) {
            return null;
        }

        return (int) $match[1] * match (strtolower($match[2])) {
            'm' => 60,
            'h' => 3600,
            default => 1,
        };
    }

    private static function timestamp(string $ts): ?Carbon
    {
        if ($ts === '') {
            return null;
        }

        try {
            return Carbon::parse($ts, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
