<?php

namespace Tailcove\Laravel\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Process\Process;
use Tailcove\Laravel\Console\Http\ApiException;
use Tailcove\Laravel\Console\Http\TailcoveApi;
use Tailcove\Laravel\Console\Http\Transport;
use Throwable;

/**
 * Connects the app to Tailcove: approve in the browser (a new source and a read-only API token come back to the
 * terminal), or pass an existing source's ingest token with --token. Then .env gets the TAILCOVE_ values and the
 * `tailcove` channel in LOG_STACK, and one test line is sent.
 *
 * Run by a coding agent (--no-interaction, or no terminal), it asks nothing, prints no progress dots, can stop
 * waiting after --wait seconds, treats an app that is already connected as done, and ends with one plain line
 * that says what happened.
 */
final class InstallCommand extends Command
{
    protected $signature = 'tailcove:install
        {--token= : Use this source ingest token instead of connecting in the browser}
        {--url= : Tailcove\'s address, for a self-hosted install}
        {--no-browser : Print the link instead of opening a browser}
        {--force : Replace TAILCOVE_ values already in .env}
        {--wait= : Stop waiting for the approval after this many seconds}';

    protected $description = 'Connect this app to Tailcove: create a source in the browser, write .env and send a test line';

    public function handle(Transport $transport, Sleeper $sleeper): int
    {
        $env = new EnvFile($this->laravel->environmentFilePath());

        if (! $env->exists()) {
            $this->error('No .env file at '.$this->laravel->environmentFilePath().'. Create one first (cp .env.example .env).');

            return self::FAILURE;
        }

        if (($env->get('TAILCOVE_TOKEN') ?? '') !== '' && ! $this->option('force')) {
            // Asked again by an agent: the app is connected already, which is what it wanted.
            if (! $this->input->isInteractive()) {
                $this->line('Tailcove: already connected (TAILCOVE_TOKEN is set in .env). Nothing changed; run it with --force to replace the token.');

                return self::SUCCESS;
            }

            if (! $this->confirm('This app already has a TAILCOVE_TOKEN. Replace it?', false)) {
                $this->line('Nothing changed. Run it with --force to replace the token.');

                return self::FAILURE;
            }
        }

        $url = rtrim((string) ($this->option('url') ?: config('tailcove.url') ?: 'https://tailcove.dev'), '/');
        $api = new TailcoveApi($transport, $url);
        $token = $this->option('token');

        $connection = is_string($token) && $token !== ''
            ? ['ingest_token' => $token]
            : $this->connectInBrowser($api, $sleeper);

        if ($connection === null) {
            if (! $this->input->isInteractive()) {
                $this->line('Tailcove: not connected. Nothing was changed.');
            }

            return self::FAILURE;
        }

        $endpoint = is_string($connection['endpoint'] ?? null) && $connection['endpoint'] !== ''
            ? $connection['endpoint']
            : (string) config('tailcove.endpoint');

        $env->set('TAILCOVE_TOKEN', (string) $connection['ingest_token']);

        if (is_string($connection['api_token'] ?? null)) {
            $env->set('TAILCOVE_API_TOKEN', $connection['api_token']);
        }

        if (is_string($connection['source']['id'] ?? null)) {
            $env->set('TAILCOVE_SOURCE', $connection['source']['id']);
        }

        if ($endpoint !== (string) config('tailcove.endpoint')) {
            $env->set('TAILCOVE_ENDPOINT', $endpoint);
        }

        if ($this->option('url')) {
            $env->set('TAILCOVE_URL', $url);
        }

        $stack = $this->addToLogStack($env);
        $env->save();

        $this->newLine();

        if (is_string($connection['source']['name'] ?? null)) {
            $team = is_string($connection['team']['name'] ?? null) ? $connection['team']['name'].' › ' : '';
            $this->components->twoColumnDetail('Connected to', $team.$connection['source']['name']);
        }

        $this->components->twoColumnDetail('Written to .env', implode(', ', array_keys(array_filter([
            'TAILCOVE_TOKEN' => true,
            'TAILCOVE_API_TOKEN' => isset($connection['api_token']),
            'TAILCOVE_SOURCE' => isset($connection['source']['id']),
            'TAILCOVE_ENDPOINT' => $endpoint !== (string) config('tailcove.endpoint'),
            'TAILCOVE_URL' => (bool) $this->option('url'),
        ]))));
        $this->components->twoColumnDetail('Log stack', $stack);

        $sent = $this->sendTestLine($api, $endpoint, (string) $connection['ingest_token']);
        $this->components->twoColumnDetail('Test line', $sent);

        $this->newLine();

        if (is_string($connection['tail_url'] ?? null)) {
            $this->line('  See it arrive in Live tail: <fg=cyan>'.OutputFormatter::escape($connection['tail_url']).'</>');
        }

        if (isset($connection['api_token'])) {
            $this->line('  Or follow your logs right here: <options=bold>php artisan tailcove:tail</>');
        } else {
            $this->line('  To follow logs here with php artisan tailcove:tail, set TAILCOVE_API_TOKEN to an API token with logs:read.');
        }

        if ($this->laravel->configurationIsCached()) {
            $this->components->warn('Your config is cached: run php artisan config:cache again so the app reads the new values.');
        }

        $this->line('  In production, set the same TAILCOVE_ values in your server\'s environment.');

        if (! $this->input->isInteractive()) {
            $this->newLine();
            $this->line('Tailcove: connected'.(is_string($connection['source']['name'] ?? null) ? ' to '.$connection['source']['name'] : '').'. .env updated. Test line '.$sent.'.');
        }

        return self::SUCCESS;
    }

    /**
     * Starts a connection, shows the code and the page, and waits for a person to approve it.
     *
     * @return array<string, mixed>|null
     */
    private function connectInBrowser(TailcoveApi $api, Sleeper $sleeper): ?array
    {
        try {
            $started = $api->startConnection([
                'app' => (string) config('app.name'),
                'environment' => (string) $this->laravel->environment(),
                'host' => gethostname() ?: null,
                'package' => self::packageVersion(),
                // Nobody at the terminal: the new source is marked as set up by a coding agent.
                'unattended' => $this->input->isInteractive() ? null : 'yes',
            ]);
        } catch (Throwable $e) {
            $this->error('Could not start connecting to Tailcove: '.$e->getMessage());

            return null;
        }

        $deviceCode = (string) ($started['device_code'] ?? '');
        $page = (string) ($started['verification_uri_complete'] ?? $started['verification_uri'] ?? '');

        $this->newLine();
        $this->line('  Open this page and check that it shows <options=bold>'.($started['user_code'] ?? '').'</>:');
        $this->line('  <fg=cyan>'.OutputFormatter::escape($page).'</>');
        $this->newLine();

        if (! $this->option('no-browser')) {
            $this->openBrowser($page);
        }

        $expiresIn = (int) ($started['expires_in'] ?? 600);
        $wait = is_numeric($this->option('wait')) ? max(1, (int) $this->option('wait')) : $expiresIn;
        $waitFor = min($wait, $expiresIn);
        $deadline = time() + $waitFor;
        $interval = max(1, (int) ($started['interval'] ?? 2));
        $dots = $this->input->isInteractive();

        $this->output->write($dots
            ? '  Waiting for you to approve it in the browser'
            : '  Waiting up to '.self::duration($waitFor).' for a person to approve it in the browser.');

        if (! $dots) {
            $this->newLine();
        }

        while (time() < $deadline) {
            $sleeper->sleep($interval);

            try {
                $payload = $api->collectConnection($deviceCode);
                $this->output->writeln($dots ? ' <fg=green>approved</>' : '  Approved.');

                return $payload;
            } catch (ApiException $e) {
                if ($e->errorCode === 'authorization_pending') {
                    if ($dots) {
                        $this->output->write('.');
                    }


                    continue;
                }

                // Asked too soon: the device flow says wait five seconds longer from now on.
                if ($e->errorCode === 'slow_down') {
                    $interval += 5;

                    continue;
                }

                if ($e->status === 429) {
                    $sleeper->sleep($e->retryAfter ?? $interval);

                    continue;
                }

                $this->newLine();
                $this->error(match ($e->errorCode) {
                    'access_denied' => 'The connection was declined in the browser. Nothing was changed.',
                    'expired_token' => 'The code expired. Run php artisan tailcove:install again.',
                    default => $e->getMessage(),
                });

                return null;
            } catch (Throwable) {
                // A dropped request while waiting: the next one tries again.
                if ($dots) {
                    $this->output->write('!');
                }
            }
        }

        $this->newLine();
        $this->error($waitFor < $expiresIn
            ? 'Not approved within '.self::duration($waitFor).'. Run php artisan tailcove:install again once the person is at the browser.'
            : 'Nobody approved it in time. Run php artisan tailcove:install again.');

        return null;
    }

    private static function duration(int $seconds): string
    {
        if ($seconds % 60 === 0) {
            return ($seconds / 60).' minute'.($seconds === 60 ? '' : 's');
        }

        return $seconds.' second'.($seconds === 1 ? '' : 's');
    }

    /** Adds `tailcove` to LOG_STACK when the app logs through the stack channel; says what it did. */
    private function addToLogStack(EnvFile $env): string
    {
        $channel = $env->get('LOG_CHANNEL') ?? 'stack';

        if ($channel !== 'stack') {
            return "LOG_CHANNEL is {$channel}: add the tailcove channel to it yourself";
        }

        $current = $env->get('LOG_STACK');
        $channels = array_values(array_filter(array_map('trim', explode(',', $current ?? 'single'))));

        if (in_array('tailcove', $channels, true)) {
            return 'LOG_STACK already has tailcove';
        }

        $channels[] = 'tailcove';
        $env->set('LOG_STACK', implode(',', $channels));

        // An app whose stack channel does not read LOG_STACK (config/logging.php from before Laravel 11) needs it there.
        $configured = config('logging.channels.stack.channels');
        $readsEnv = ! is_array($configured) || array_values($configured) === array_values(array_filter(array_map('trim', explode(',', $current ?? 'single'))));

        return 'LOG_STACK='.implode(',', $channels).($readsEnv ? '' : ' (also add tailcove to the stack channel in config/logging.php)');
    }

    private function sendTestLine(TailcoveApi $api, string $endpoint, string $token): string
    {
        try {
            $api->ingest($endpoint, $token, [[
                'message' => 'Tailcove is connected',
                'level' => 'info',
                'context' => ['sent_by' => 'php artisan tailcove:install', 'environment' => (string) $this->laravel->environment()],
                'host' => gethostname() ?: '',
                'ts' => Carbon::now()->format('Y-m-d\TH:i:s.vP'),
            ]]);

            return 'sent';
        } catch (ApiException $e) {
            return $e->status === 401 ? 'refused: the ingest token was not accepted' : 'not sent: '.$e->getMessage();
        } catch (Throwable $e) {
            return 'not sent: '.$e->getMessage();
        }
    }

    private function openBrowser(string $url): void
    {
        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', $url],
            'Windows' => ['cmd', '/c', 'start', '', $url],
            default => ['xdg-open', $url],
        };

        try {
            (new Process($command))->setTimeout(5)->run();
        } catch (Throwable) {
            // No browser here (a server over SSH): the link is printed above.
        }
    }

    private static function packageVersion(): ?string
    {
        if (! class_exists(InstalledVersions::class) || ! InstalledVersions::isInstalled('tailcove/laravel')) {
            return null;
        }

        return InstalledVersions::getPrettyVersion('tailcove/laravel');
    }
}
