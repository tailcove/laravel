<?php

use Tailcove\Laravel\Console\EnvFile;

function envFileWith(string $contents): array
{
    $path = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($path, $contents);

    return [$path, new EnvFile($path)];
}

it('changes a key where it is and adds a new one at the end, leaving the rest alone', function () {
    [$path, $env] = envFileWith("APP_NAME=Shop\n# comment\nLOG_STACK=single\nAPP_KEY=base64:abc\n");

    $env->set('LOG_STACK', 'single,tailcove');
    $env->set('TAILCOVE_TOKEN', 'tok-1');
    $env->save();

    expect(file_get_contents($path))->toBe("APP_NAME=Shop\n# comment\nLOG_STACK=single,tailcove\nAPP_KEY=base64:abc\nTAILCOVE_TOKEN=tok-1\n");
    unlink($path);
});

it('adds a line break before a new key when the file has none at the end', function () {
    [$path, $env] = envFileWith('APP_NAME=Shop');

    $env->set('TAILCOVE_TOKEN', 'tok-1');
    $env->save();

    expect(file_get_contents($path))->toBe("APP_NAME=Shop\nTAILCOVE_TOKEN=tok-1\n");
    unlink($path);
});

it('reads quoted and bare values', function () {
    [$path, $env] = envFileWith("A=plain\nB=\"two words\"\nC='single'\n");

    expect($env->get('A'))->toBe('plain')
        ->and($env->get('B'))->toBe('two words')
        ->and($env->get('C'))->toBe('single')
        ->and($env->get('MISSING'))->toBeNull();
    unlink($path);
});

it('quotes only what dotenv would misread, and never treats $ as a backreference', function () {
    [$path, $env] = envFileWith("TOKEN=old\n");

    $env->set('TOKEN', '7|abc$1');
    $env->set('NAME', 'two words');
    $env->set('PIPE', '7|abc');
    $env->save();

    expect(file_get_contents($path))->toBe("TOKEN=\"7|abc\$1\"\nNAME=\"two words\"\nPIPE=7|abc\n");
    unlink($path);
});
