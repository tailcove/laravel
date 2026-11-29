<?php

namespace Tailcove\Laravel\Support;

/**
 * Strict reading of an on/off setting that may come from an env variable, a
 * published config file or a channel's own config.
 *
 * A setting that's on by default only turns off for false, 0, "false", "0",
 * "off" or "no"; one that's off by default only turns on for true, 1, "true",
 * "1", "on" or "yes". Anything else (a typo, an empty string) keeps the
 * default, so a mistyped value never quietly switches a protection off.
 */
final class Flag
{
    private const OFF = ['false', '0', 'off', 'no'];

    private const ON = ['true', '1', 'on', 'yes'];

    public static function parse(mixed $value, bool $default): bool
    {
        if ($default) {
            return ! self::matches($value, false, self::OFF);
        }

        return self::matches($value, true, self::ON);
    }

    /**
     * @param  list<string>  $words
     */
    private static function matches(mixed $value, bool $bool, array $words): bool
    {
        if (is_bool($value)) {
            return $value === $bool;
        }

        if (is_int($value)) {
            return $value === ($bool ? 1 : 0);
        }

        return is_string($value) && in_array(strtolower(trim($value)), $words, true);
    }

    /**
     * A list of names from an array or a comma-separated string.
     *
     * @return list<string>
     */
    public static function list(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        $names = [];

        foreach ($value as $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[] = trim($name);
            }
        }

        return $names;
    }
}
