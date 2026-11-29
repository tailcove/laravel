<?php

namespace Tailcove\Laravel\Support;

use JsonSerializable;
use Throwable;

/**
 * Masks secrets in a log entry before it leaves the process, with the same
 * rules and placeholders the Tailcove server uses.
 *
 * Text (the message and every string in the context) goes through two
 * passes, in this order:
 * - keys: credentials known by their shape (JWTs, AWS access key ids,
 *   Stripe, GitHub, Slack and Google keys, private key blocks) become `[key]`;
 * - secrets: the value after a key that names a secret (`password=...`,
 *   `"token": "..."`, `Authorization: Bearer ...`) becomes `[redacted]`.
 *
 * In the context, a key that names a secret loses its whole value (unless the
 * value is null or a boolean, which say nothing secret).
 *
 * Every scan is a single pass with bounded lookahead and no regular
 * expressions, so a hostile line can't make it slow.
 */
final class SecretMasker
{
    public const REDACTED = '[redacted]';

    public const KEY = '[key]';

    public const MAX_DEPTH = 32;

    private const MAX_KEY = 64;

    private const MAX_SECRET = 512;

    private const MAX_RUN = 4096;

    private const MAX_PEM = 16384;

    /** The characters of a key name and of a credential run, for strspn/strcspn. */
    private const WORD_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-.';

    /** A key that names a secret holds one of these (case aside); a text with none of them has nothing for secrets(). */
    private const SECRET_HINTS = ['pass', 'pwd', 'secret', 'token', 'key', 'auth', 'cookie', 'jwt', 'session', 'credential', 'dsn', 'connection', 'signature'];

    /** Every shape keys() knows starts with one of these; a text with none of them has nothing for it. */
    private const KEY_HINTS = ['eyJ', 'AKIA', 'ASIA', 'AGPA', 'AIDA', 'AROA', 'ANPA', 'ANVA', 'AIPA', 'AIza', 'sk_live_', 'sk_test_', 'rk_live_', 'rk_test_', 'whsec_', 'ghp_', 'gho_', 'ghu_', 'ghs_', 'ghr_', 'github_pat_', 'xox', '-----BEGIN '];

    /**
     * Key names (lower case, without - _ . and spaces) that hold a secret whole. Not `session_id`: it's an
     * identifier that groups a visit, not a credential.
     */
    private const SECRET_KEYS = ['pwd', 'pass', 'passphrase', 'auth', 'cookies', 'setcookie', 'jwt', 'credentials', 'credential', 'dsn', 'connectionstring'];

    /** Key names ending in one of these hold a secret: db_password, x-api-key, csrf_token, aws_secret_access_key. */
    private const SECRET_SUFFIXES = ['password', 'passwd', 'secret', 'token', 'apikey', 'privatekey', 'secretkey', 'accesskey', 'secretaccesskey', 'authorization', 'cookie', 'signature'];

    /** Headers that carry a credential, whose value is taken after a bare `Name: `. */
    private const CREDENTIAL_HEADERS = ['authorization', 'proxyauthorization', 'cookie', 'setcookie', 'xapikey', 'apikey', 'xauthtoken'];

    private const AWS_PREFIXES = ['AKIA', 'ASIA', 'AGPA', 'AIDA', 'AROA', 'ANPA', 'ANVA', 'AIPA'];

    private const PREFIXED_KEYS = ['sk_live_' => 10, 'sk_test_' => 10, 'rk_live_' => 10, 'rk_test_' => 10, 'whsec_' => 20, 'ghp_' => 30, 'gho_' => 30, 'ghu_' => 30, 'ghs_' => 30, 'ghr_' => 30];

    /** @var array<string, true> */
    private array $extraKeys = [];

    /**
     * @param  iterable<mixed>  $secretKeys  extra key names to treat as secret, matched as whole names
     */
    public function __construct(iterable $secretKeys = [])
    {
        foreach ($secretKeys as $key) {
            if (! is_string($key)) {
                continue;
            }

            $name = self::normalize($key);

            if ($name !== '' && strlen($name) <= self::MAX_KEY) {
                $this->extraKeys[$name] = true;
            }
        }
    }

    /**
     * Masks the text rules in a string: keys first, then secrets.
     */
    public function maskText(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        return $this->secrets(self::keys($text));
    }

    /**
     * Returns a masked copy of a context array. The caller's array is never
     * changed. Levels deeper than MAX_DEPTH are left as they are.
     *
     * @param  array<int|string, mixed>  $context
     * @return array<int|string, mixed>
     */
    public function maskContext(array $context): array
    {
        return $this->walk($context, 1);
    }

    /**
     * Whether a key names a secret: compared without case, `-`, `_`, `.` or
     * spaces, against whole names and endings, plus the configured extra
     * names. `DB_PASSWORD`, `x-api-key` and `Set-Cookie` count; `max_tokens`
     * and `password_changed_at` don't.
     */
    public function isSecretKey(string $key): bool
    {
        if ($key === '' || strlen($key) > self::MAX_KEY) {
            return false;
        }

        $name = self::normalize($key);

        if ($name === '') {
            return false;
        }

        if (in_array($name, self::SECRET_KEYS, true) || isset($this->extraKeys[$name])) {
            return true;
        }

        foreach (self::SECRET_SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @return array<int|string, mixed>
     */
    private function walk(array $node, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return $node;
        }

        foreach ($node as $key => $value) {
            // A key that names a secret loses its whole value, a nested array included (`cookies: {...}`).
            // Booleans and nulls say nothing secret (`has_password: true`) and stay.
            if (is_string($key) && $value !== null && ! is_bool($value) && $this->isSecretKey($key)) {
                $node[$key] = self::REDACTED;

                continue;
            }

            if (is_object($value)) {
                $value = self::plain($value);
            }

            if (is_string($value)) {
                $node[$key] = $this->maskText($value);
            } elseif (is_array($value)) {
                $node[$key] = $this->walk($value, $depth + 1);
            }
        }

        return $node;
    }

    /**
     * What an object in the context will look like once it's JSON encoded, so
     * its fields can be masked too. An exception is rendered the way
     * ContextProcessor renders one.
     *
     * @return mixed the plain value, or the object itself when it can't be encoded
     */
    private static function plain(object $value): mixed
    {
        if ($value instanceof Throwable) {
            return ExceptionFormatter::format($value);
        }

        if (! $value instanceof JsonSerializable && get_object_vars($value) === []) {
            return $value;
        }

        $json = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? $value : json_decode($json, true);
    }

    /**
     * `key=value`, `"key": "value"` and `Authorization: value` where the key
     * names a secret. One pass: each word is read once, and a value once.
     */
    private function secrets(string $text): string
    {
        // Extra key names can be anything, so with any configured the hint check can't rule a line out.
        if ($this->extraKeys === [] && ! self::containsAny($text, self::SECRET_HINTS, true)) {
            return $text;
        }

        $length = strlen($text);
        $offset = 0;
        $out = '';
        $i = 0;

        while ($i < $length) {
            $i += strcspn($text, self::WORD_CHARS, $i);

            if ($i >= $length) {
                break;
            }

            $start = $i;
            $i += strspn($text, self::WORD_CHARS, $i);
            $key = substr($text, $start, $i - $start);

            if (! $this->isSecretKey($key)) {
                continue;
            }

            $keyQuoted = $start > 0 && ($text[$start - 1] === '"' || $text[$start - 1] === "'");
            $j = $i;

            if ($keyQuoted && $j < $length && $text[$j] === $text[$start - 1]) {
                $j++;
            }

            while ($j < $length && $text[$j] === ' ') {
                $j++;
            }

            if ($j >= $length || ($text[$j] !== '=' && $text[$j] !== ':')) {
                continue;
            }

            $colon = $text[$j] === ':';
            $j++;

            while ($j < $length && $text[$j] === ' ') {
                $j++;
            }

            $quote = $j < $length && ($text[$j] === '"' || $text[$j] === "'") ? $text[$j] : null;
            $header = in_array(self::normalize($key), self::CREDENTIAL_HEADERS, true);

            // A colon in prose ("password: too short") is not a value; JSON, quoted values and credential headers are.
            if ($colon && ! $keyQuoted && $quote === null && ! $header) {
                continue;
            }

            $valueStart = $quote === null ? $j : $j + 1;
            $valueEnd = $valueStart;

            // Already masked (by an earlier pass): left exactly as it is, so masking twice changes nothing.
            foreach ([self::REDACTED, self::KEY] as $placeholder) {
                if (substr($text, $valueStart, strlen($placeholder)) === $placeholder) {
                    $i = max($i, $valueStart + strlen($placeholder));

                    continue 2;
                }
            }

            if ($quote !== null) {
                while ($valueEnd < $length && $valueEnd - $valueStart < self::MAX_SECRET && $text[$valueEnd] !== $quote) {
                    $valueEnd += $text[$valueEnd] === '\\' && $valueEnd + 1 < $length ? 2 : 1;
                }
            } else {
                // A header's scheme word ("Bearer abc", "Basic abc") goes with its credential.
                $stop = $header ? " \t\r\n,;&\"'" : " \t\r\n,;&\"'}])";
                $scheme = strtolower(substr($text, $valueStart, 7));

                if ($header && (str_starts_with($scheme, 'bearer ') || str_starts_with($scheme, 'basic '))) {
                    $valueEnd += str_starts_with($scheme, 'bearer ') ? 7 : 6;
                }

                while ($valueEnd < $length && $valueEnd - $valueStart < self::MAX_SECRET && ! str_contains($stop, $text[$valueEnd])) {
                    $valueEnd++;
                }
            }

            $valueEnd = min($valueEnd, $length);

            if ($valueEnd > $valueStart) {
                $out .= substr($text, $offset, $valueStart - $offset).self::REDACTED;
                $offset = $valueEnd;
            }

            $i = max($i, $valueEnd);
        }

        return $out.substr($text, $offset);
    }

    /**
     * Credentials known by their shape, and private key blocks.
     */
    private static function keys(string $text): string
    {
        if (! self::containsAny($text, self::KEY_HINTS, false)) {
            return $text;
        }

        $text = self::pemBlocks($text);
        $length = strlen($text);
        $offset = 0;
        $out = '';
        $i = 0;

        while ($i < $length) {
            $i += strcspn($text, self::WORD_CHARS, $i);

            if ($i >= $length) {
                break;
            }

            $start = $i;
            $i += strspn($text, self::WORD_CHARS, $i);
            $end = $i;

            if ($end - $start > self::MAX_RUN) {
                continue;
            }

            // A full stop or a dash that ends a sentence is not part of the key.
            while ($end > $start && ($text[$end - 1] === '.' || $text[$end - 1] === '-')) {
                $end--;
            }

            // An unsigned JWT ends in its own dot (an empty signature): give it back.
            if ($end < $i && $text[$end] === '.' && substr($text, $start, 3) === 'eyJ' && substr_count($text, '.', $start, $end - $start) === 1) {
                $end++;
            }

            if (self::isKnownKey(substr($text, $start, $end - $start))) {
                $out .= substr($text, $offset, $start - $offset).self::KEY;
                $offset = $end;
            }
        }

        return $out.substr($text, $offset);
    }

    private static function isKnownKey(string $run): bool
    {
        $length = strlen($run);

        // The shortest shape is a Slack token, 15 characters.
        if ($length < 15) {
            return false;
        }

        // A JWT: three base64url parts, the first two at least 10 long, the header starting `eyJ` ({").
        if (str_starts_with($run, 'eyJ')) {
            $parts = explode('.', $run);

            return count($parts) === 3 && strlen($parts[0]) >= 10 && strlen($parts[1]) >= 10
                && self::isBase64Url($parts[0]) && self::isBase64Url($parts[1]) && ($parts[2] === '' || self::isBase64Url($parts[2]));
        }

        // An AWS access key id: a four-letter kind and 16 upper-case letters or digits.
        if ($length === 20 && in_array(substr($run, 0, 4), self::AWS_PREFIXES, true)) {
            return strspn($run, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 4) === 16;
        }

        // A Google API key: AIza and 35 more.
        if ($length === 39 && str_starts_with($run, 'AIza')) {
            return self::isBase64Url(substr($run, 4));
        }

        foreach (self::PREFIXED_KEYS as $prefix => $minimum) {
            if (str_starts_with($run, $prefix)) {
                $rest = substr($run, strlen($prefix));

                return strlen($rest) >= $minimum && ctype_alnum($rest);
            }
        }

        if (str_starts_with($run, 'github_pat_')) {
            $rest = substr($run, 11);

            return strlen($rest) >= 40 && ctype_alnum(str_replace('_', '', $rest));
        }

        // A Slack token: xoxb-, xoxp-, xoxa-, xoxr-, xoxs-.
        if (str_starts_with($run, 'xox') && str_contains('bpars', $run[3]) && $run[4] === '-') {
            return ctype_alnum(str_replace('-', '', substr($run, 5)));
        }

        return false;
    }

    private static function isBase64Url(string $part): bool
    {
        return $part !== '' && ctype_alnum(str_replace(['-', '_'], '', $part));
    }

    /**
     * `-----BEGIN ... PRIVATE KEY-----` up to its END line (or up to 16 KiB
     * when it has none) becomes `[key]`. Public keys stay.
     */
    private static function pemBlocks(string $text): string
    {
        if (! str_contains($text, '-----BEGIN ')) {
            return $text;
        }

        $offset = 0;
        $out = '';

        while (($begin = strpos($text, '-----BEGIN ', $offset)) !== false) {
            $header = strpos(substr($text, $begin + 11, 80), '-----');
            $headerEnd = $header === false ? false : $begin + 11 + $header;

            if ($headerEnd === false || ! str_ends_with(substr($text, $begin, $headerEnd - $begin), 'PRIVATE KEY')) {
                $out .= substr($text, $offset, $begin + 11 - $offset);
                $offset = $begin + 11;

                continue;
            }

            $window = substr($text, $headerEnd + 5, self::MAX_PEM);
            $endAt = strpos($window, '-----END ');
            $close = $endAt === false ? false : strpos($window, '-----', $endAt + 9);
            $stop = $close === false ? $headerEnd + 5 + strlen($window) : $headerEnd + 5 + $close + 5;

            $out .= substr($text, $offset, $begin - $offset).self::KEY;
            $offset = $stop;
        }

        return $out.substr($text, $offset);
    }

    /**
     * @param  list<string>  $needles
     */
    private static function containsAny(string $text, array $needles, bool $caseless): bool
    {
        foreach ($needles as $needle) {
            if (($caseless ? stripos($text, $needle) : strpos($text, $needle)) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $key): string
    {
        return str_replace(['-', '_', '.', ' '], '', strtolower($key));
    }
}
