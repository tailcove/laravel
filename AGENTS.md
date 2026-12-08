# AGENTS.md

Notes for coding assistants (Cursor, Claude Code, Copilot, Codex and others). The first part is for adding this
package to a Laravel app. The second is for working on the package itself.

## Adding Tailcove to a Laravel app

Requirements: PHP 8.1 or newer, Laravel 10 to 13.

1. Install the package:

   ```bash
   composer require tailcove/laravel
   ```

2. Connect the app. Ask the person for their source's ingest token if you don't have it; never invent one.

   ```bash
   php artisan tailcove:install --no-interaction --token=THE_INGEST_TOKEN
   ```

   This writes `TAILCOVE_TOKEN` to `.env`, adds `tailcove` to `LOG_STACK` and sends a test line. It asks no
   questions and ends with one line that starts with `Tailcove:` and says what happened. Running it again on an app
   that's already connected changes nothing and still succeeds.

   Without `--token`, the command prints a link and a code for the person to approve in their browser, and creates a
   new source. Show them the link and wait. If your terminal stops commands after two minutes, add `--wait=110` and run
   it again if it ends before they approve.

3. Use Laravel's logger as the app already does. Nothing else changes:

   ```php
   Log::info('Order placed', ['order_id' => $order->id]);
   ```

### Rules

- Keep the token in `.env` (and the server's environment in production), never in code or git. Add `TAILCOVE_TOKEN=`
  without a value to `.env.example`.
- Keep the app's existing log channels. Tailcove is added to the stack, not swapped in.
- If `LOG_CHANNEL` isn't `stack`, the install command says so. Add `tailcove` to the channel the app uses rather than
  changing `LOG_CHANNEL`.
- If the config is cached, run `php artisan config:cache` again after the install.
- Queue workers and Horizon need the same `TAILCOVE_TOKEN` as the web app. A missing token there is the usual reason
  job logs don't arrive.
- Put the changing values in the context array and keep the message the same every time
  (`Log::info('Order placed', ['order_id' => 42])`, not `"Order 42 placed"`), so lines can be counted and searched.

Every option is an environment variable; the README lists them. The ones people change most: `TAILCOVE_DISPATCH=queue`
to send from a queued job, `TAILCOVE_LOG_SLOW_QUERIES=true`, `TAILCOVE_LOG_FAILED_JOBS=true`.

## Working on this package

```bash
composer install
vendor/bin/pest
```

- Code is in `src/`, tests in `tests/` (Pest). Every change comes with a test.
- Supports PHP 8.1 and Laravel 10 to 13: no syntax or framework calls newer than that.
- The package has no HTTP client dependency; it sends with curl. Keep it that way.
- Logging must never break the host app: a failed send is caught and written to PHP's error log, never thrown.
- Changes go through a pull request to `main`. A new version is tagged automatically after a green `main`.
