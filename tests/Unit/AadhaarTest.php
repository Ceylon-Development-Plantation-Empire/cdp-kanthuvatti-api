<?php

use App\Support\Verhoeff;

it('checks the Verhoeff check digit', function () {
    $number = Verhoeff::generate('23412341234');

    expect(Verhoeff::isValid($number))->toBeTrue()
        ->and(Verhoeff::isValid(substr($number, 0, 11).((($number[11] + 1) % 10))))->toBeFalse()
        ->and(Verhoeff::isValid('abc'))->toBeFalse();
});
