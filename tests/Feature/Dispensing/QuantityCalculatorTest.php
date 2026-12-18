<?php

use App\Services\Pharmacy\QuantityCalculator;

it('derives the total supply or requests manual confirmation', function ($dose, $frequency, $days, $expected) {
    expect((new QuantityCalculator)->prescribed($dose, $frequency, $days))->toBe($expected);
})->with([
    ['1 tablet', '1-0-1', 3, 6], ['1 tablet', '0-0-1', 4, 4], ['1 tab', 'OD', 3, 3],
    ['2 caps', 'BD', 4, 16], ['½ tab', 'TDS', 3, 5], ['1/2 tab', 'QID', 3, 6],
    ['1 tablet', 'SOS', 2, 2], ['1 tablet', 'HS', 2, 2], ['5 ml', 'BD', 3, null],
    ['1 tab', 'variable', 3, null], ['1/0 tab', 'BD', 3, null], ['1 tab', 'BD', null, null],
    ['1 tablet', 'QID', 300, 1200],
]);

it('reads plain-English frequencies doctors type', function () {
    $calc = new QuantityCalculator;

    expect($calc->prescribed('1 tablet', 'twice daily', 10))->toBe(20)
        ->and($calc->prescribed('1 tablet', 'Once a day', 5))->toBe(5)
        ->and($calc->prescribed('2 tablets', 'three times a day', 3))->toBe(18)
        ->and($calc->prescribed('1 tablet', 'every now and then', 3))->toBeNull();
});
