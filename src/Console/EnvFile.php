<?php

namespace Tailcove\Laravel\Console;

/**
 * Reads and sets keys in a .env file, leaving every other line as it was. A key that exists is changed where it is;
 * a new one is added at the end.
 */
final class EnvFile
{
    private string $contents;

    public function __construct(private readonly string $path)
    {
        $this->contents = is_file($path) ? (string) file_get_contents($path) : '';
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function get(string $key): ?string
    {
        if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $this->contents, $match) !== 1) {
            return null;
        }

        $value = trim($match[1]);

        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[strlen($value) - 1] === $value[0]) {
            $value = substr($value, 1, -1);
        }

        return $value;
    }

    public function set(string $key, string $value): void
    {
        $line = $key.'='.self::quote($value);
        $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

        if (preg_match($pattern, $this->contents) === 1) {
            $this->contents = (string) preg_replace_callback($pattern, static fn (): string => $line, $this->contents, 1);

            return;
        }

        if ($this->contents !== '' && ! str_ends_with($this->contents, "\n")) {
            $this->contents .= "\n";
        }

        $this->contents .= $line."\n";
    }

    public function save(): void
    {
        file_put_contents($this->path, $this->contents);
    }

    /** Quotes a value only when dotenv would read it differently bare (spaces, #, quotes, $). */
    private static function quote(string $value): string
    {
        if ($value === '' || preg_match('/[\s#"\'$\\\\]/', $value) !== 1) {
            return $value;
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
