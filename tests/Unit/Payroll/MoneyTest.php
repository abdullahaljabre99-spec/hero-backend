<?php

use App\Domain\Payroll\Support\Money;

test('add/sub/mul/div use bcmath and stay exact for typical monetary values', function () {
    expect(Money::add('10.10', '0.20'))->toBe('10.300000');
    expect(Money::sub('10.30', '0.10'))->toBe('10.200000');
    expect(Money::mul('19.99', '3'))->toBe('59.970000');
    expect(Money::div('100', '3'))->toStartWith('33.333333');
});

test('round produces a 2-decimal string using round-half-up, never float rounding', function () {
    expect(Money::round('10.005'))->toBe('10.01');
    expect(Money::round('10.004'))->toBe('10.00');
    expect(Money::round('10'))->toBe('10.00');
    expect(Money::round('-10.005'))->toBe('-10.01');
});

test('sum rounds the final total once, not each addend', function () {
    expect(Money::sum(['10.111', '10.111', '10.111']))->toBe('30.33');
});

test('div by zero returns 0 rather than throwing', function () {
    expect(Money::div('100', '0'))->toBe('0');
});

test('a classic float-unsafe sum is exact under Money but would not be under native float math', function () {
    // 0.1 + 0.2 !== 0.3 in IEEE-754 float arithmetic; bcmath must not
    // reproduce that drift for money.
    expect(Money::round(Money::add('0.1', '0.2')))->toBe('0.30');
});
