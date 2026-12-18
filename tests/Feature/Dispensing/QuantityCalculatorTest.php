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
