<?php

use Tailcove\Laravel\Support\SecretMasker;

dataset('secrets on text', [
    'query string' => ['GET /reset?email=a&token=abc123&x=1', 'GET /reset?email=a&token=[redacted]&x=1'],
    'key=value' => ['level=info db_password=hunter2 user=ada', 'level=info db_password=[redacted] user=ada'],
    'json string' => ['{"user":"ada","password":"hunter 2","ok":true}', '{"user":"ada","password":"[redacted]","ok":true}'],
    'json number' => ['{"api_key": 12345, "n": 1}', '{"api_key": [redacted], "n": 1}'],
    'escaped quote' => ['{"secret":"a\"b","n":1}', '{"secret":"[redacted]","n":1}'],
    'authorization header' => ['Authorization: Bearer abc.def', 'Authorization: [redacted]'],
    'cookie header' => ['Cookie: session=abc; theme=dark', 'Cookie: [redacted]; theme=dark'],
    'api key header' => ['X-Api-Key: k_123', 'X-Api-Key: [redacted]'],
    'aws secret' => ['AWS_SECRET_ACCESS_KEY=wJalrXUtnFEMI/K7MDENG', 'AWS_SECRET_ACCESS_KEY=[redacted]'],
    'prose colon' => ['password: too short', 'password: too short'],
    'counts' => ['max_tokens=300 token_count=12', 'max_tokens=300 token_count=12'],
    'suffix only with a value' => ['notpassword=1 xpassword', 'notpassword=[redacted] xpassword'],
]);

dataset('keys on text', [
    'signed jwt' => ['jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.c2lnbmF0dXJl.', 'jwt [key].'],
    'unsigned jwt' => ['eyJhbGciOiJub25lIn0.eyJzdWIiOiIxMjM0NSJ9.', '[key]'],
    'aws access key id' => ['key AKIAIOSFODNN7EXAMPLE used', 'key [key] used'],
    'stripe' => ['sk_live_51Hx2abcDEF123ghiJKL and whsec_abcdefghij1234567890XYZ', '[key] and [key]'],
    'github' => ['ghp_aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789', '[key]'],
    'github fine-grained' => ['github_pat_11ABCDEFG0123456789_abcdefghijklmnopqrstuvwxyzABCDEFGHIJ', '[key]'],
    'slack' => ['xoxb-1234567890-abcdefghij', '[key]'],
    'google' => ['AIzaSyA1234567890abcdefghijklmnopqrstuv', '[key]'],
    'private key block' => ["k=-----BEGIN RSA PRIVATE KEY-----\nMIIEow\nIBAAK\n-----END RSA PRIVATE KEY----- done", 'k=[key] done'],
    'public key block' => ["-----BEGIN PUBLIC KEY-----\nMIIB\n-----END PUBLIC KEY-----", "-----BEGIN PUBLIC KEY-----\nMIIB\n-----END PUBLIC KEY-----"],
    'stripe publishable' => ['pk_live_51Hx2abcDEF123ghiJKL', 'pk_live_51Hx2abcDEF123ghiJKL'],
    'too short' => ['eyJ is not a token, AKIA too short, sk_live_x', 'eyJ is not a token, AKIA too short, sk_live_x'],
]);

it('masks secret values in text', function (string $in, string $out) {
    expect((new SecretMasker)->maskText($in))->toBe($out);
})->with('secrets on text');

it('masks credentials known by their shape', function (string $in, string $out) {
    expect((new SecretMasker)->maskText($in))->toBe($out);
})->with('keys on text');

it('knows which keys name a secret', function () {
    $masker = new SecretMasker;

    foreach (['DB_PASSWORD', 'x-api-key', 'apiKey', 'aws.secret_access_key', 'Set-Cookie', 'csrf_token', 'client_secret', 'privateKey', 'pwd', 'cookies'] as $key) {
        expect($masker->isSecretKey($key))->toBeTrue("{$key} should be secret");
    }

    foreach (['max_tokens', 'token_count', 'password_changed_at', 'user', 'secretary', 'tokens', 'has_password_reset', '', 'session_id', 'sessionId', str_repeat('a', 57).'password'] as $key) {
        expect($masker->isSecretKey($key))->toBeFalse("{$key} should not be secret");
    }
});

it('masks the shared context case', function () {
    $context = json_decode('{"request":{"headers":{"Authorization":"Bearer abc","Accept":"json"},"cookies":{"sid":"x","theme":"dark"}},"user":{"id":7,"DB_PASSWORD":1234,"has_password":true,"api_key":null},"note":"key sk_live_51Hx2abcDEF123ghiJKL here","max_tokens":300}', true);
    $expected = json_decode('{"request":{"headers":{"Authorization":"[redacted]","Accept":"json"},"cookies":"[redacted]"},"user":{"id":7,"DB_PASSWORD":"[redacted]","has_password":true,"api_key":null},"note":"key [key] here","max_tokens":300}', true);
    $original = $context;

    $masker = new SecretMasker;

    expect($masker->maskText('GET /login?token=abc123'))->toBe('GET /login?token=[redacted]')
        ->and($masker->maskContext($context))->toBe($expected)
        ->and($context)->toBe($original);
});

it('leaves values that are already masked as they are', function (string $text) {
    expect((new SecretMasker)->maskText($text))->toBe($text);
})->with([
    'GET /reset?token=[redacted]&x=1',
    'api_key=[key] next',
    '{"password":"[redacted]","n":1}',
]);

it('changes nothing when a shared secrets vector is masked twice', function (string $in, string $out) {
    $masker = new SecretMasker;

    expect($masker->maskText($masker->maskText($in)))->toBe($out);
})->with('secrets on text');

it('changes nothing when a shared keys vector is masked twice', function (string $in, string $out) {
    $masker = new SecretMasker;

    expect($masker->maskText($masker->maskText($in)))->toBe($out);
})->with('keys on text');

it('masks the shared context case twice to the same result', function () {
    $context = json_decode('{"request":{"headers":{"Authorization":"Bearer abc","Accept":"json"},"cookies":{"sid":"x","theme":"dark"}},"user":{"id":7,"DB_PASSWORD":1234,"has_password":true,"api_key":null},"note":"key sk_live_51Hx2abcDEF123ghiJKL here","max_tokens":300}', true);
    $masker = new SecretMasker;
    $once = $masker->maskContext($context);

    expect($masker->maskContext($once))->toBe($once);
});

it('applies the text rules to string items in lists', function () {
    $masked = (new SecretMasker)->maskContext(['bindings' => ['ada@example.com', 'password=hunter2', 42, null]]);

    expect($masked['bindings'])->toBe(['ada@example.com', 'password=[redacted]', 42, null]);
});

it('leaves levels deeper than the depth cap as they are', function () {
    $deep = ['password' => 'hunter2'];

    for ($i = 0; $i < SecretMasker::MAX_DEPTH; $i++) {
        $deep = ['level' => $deep];
    }

    $masked = (new SecretMasker)->maskContext(['shallow' => ['password' => 'x'], 'deep' => $deep]);

    $node = $masked['deep'];

    for ($i = 0; $i < SecretMasker::MAX_DEPTH; $i++) {
        $node = $node['level'];
    }

    expect($masked['shallow']['password'])->toBe('[redacted]')
        ->and($node['password'])->toBe('hunter2');
});

it('masks the fields of objects and exceptions in the context', function () {
    $dto = new class
    {
        public string $email = 'ada@example.com';

        public string $apiKey = 'k_123';
    };

    $masked = (new SecretMasker)->maskContext([
        'user' => $dto,
        'error' => new RuntimeException('login failed for password=hunter2'),
    ]);

    expect($masked['user'])->toBe(['email' => 'ada@example.com', 'apiKey' => '[redacted]'])
        ->and($masked['error']['class'])->toBe(RuntimeException::class)
        ->and($masked['error']['message'])->toBe('login failed for password=[redacted]');
});

it('treats extra secret keys as whole names', function () {
    $masker = new SecretMasker(['customer_ssn', 'IBAN']);

    expect($masker->isSecretKey('customer_ssn'))->toBeTrue()
        ->and($masker->isSecretKey('Customer-SSN'))->toBeTrue()
        ->and($masker->isSecretKey('iban'))->toBeTrue()
        ->and($masker->isSecretKey('old_customer_ssn'))->toBeFalse()
        ->and($masker->maskText('customer_ssn=123-45-6789 plan=pro'))->toBe('customer_ssn=[redacted] plan=pro')
        ->and($masker->maskContext(['customer_ssn' => '123-45-6789', 'plan' => 'pro']))->toBe(['customer_ssn' => '[redacted]', 'plan' => 'pro'])
        ->and((new SecretMasker)->maskText('customer_ssn=123-45-6789'))->toBe('customer_ssn=123-45-6789');
});

it('returns an ordinary line untouched', function () {
    $line = 'GET /orders/42 200 in 12ms user=ada';

    expect((new SecretMasker)->maskText($line))->toBe($line);
});

it('finishes hostile input in well under a second', function (string $hostile) {
    $masker = new SecretMasker;

    $started = microtime(true);
    $masker->maskText($hostile);
    $masker->maskContext(['note' => $hostile]);
    $elapsed = microtime(true) - $started;

    expect(strlen($hostile))->toBeGreaterThanOrEqual(200_000)
        ->and($elapsed)->toBeLessThan(1.0);
})->with([
    'secret keys' => [str_repeat('password=', 22_300)],
    'quoted secret keys' => [str_repeat('"token": "', 20_000)],
    'jwt prefixes' => [str_repeat('eyJ', 66_700)],
    'pem headers' => [str_repeat('-----BEGIN ', 18_200)],
]);
