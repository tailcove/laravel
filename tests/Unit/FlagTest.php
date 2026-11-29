<?php

use Tailcove\Laravel\Support\Flag;

it('turns a default-on setting off only for an explicit off value', function (mixed $value, bool $expected) {
    expect(Flag::parse($value, true))->toBe($expected);
})->with([
    'bool false' => [false, false],
    'int 0' => [0, false],
    '"false"' => ['false', false],
    '"0"' => ['0', false],
    '"off"' => ['off', false],
    '"no"' => ['no', false],
    '" OFF "' => [' OFF ', false],
    'bool true' => [true, true],
    'null' => [null, true],
    'empty string' => ['', true],
    'typo' => ['flase', true],
    '"disabled"' => ['disabled', true],
    'int 2' => [2, true],
]);

it('turns a default-off setting on only for an explicit on value', function (mixed $value, bool $expected) {
    expect(Flag::parse($value, false))->toBe($expected);
})->with([
    'bool true' => [true, true],
    'int 1' => [1, true],
    '"true"' => ['true', true],
    '"1"' => ['1', true],
    '"on"' => ['on', true],
    '"yes"' => ['Yes', true],
    'bool false' => [false, false],
    'null' => [null, false],
    'empty string' => ['', false],
    '"enabled"' => ['enabled', false],
    'int 2' => [2, false],
]);

it('reads a list from an array or a comma-separated string', function () {
    expect(Flag::list('customer_ssn, iban,,'))->toBe(['customer_ssn', 'iban'])
        ->and(Flag::list(['customer_ssn', ' ', 7, 'iban']))->toBe(['customer_ssn', 'iban'])
        ->and(Flag::list(null))->toBe([]);
});
