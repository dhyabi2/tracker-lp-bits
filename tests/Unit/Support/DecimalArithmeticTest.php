<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Decimal;
use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * ADR 0036 regression matrix: fractional operands must survive — the
 * pre-fix bare bcsub truncated to integer with bcmath.scale = 0.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class DecimalArithmeticTest extends TestCase
{
    public function test_sub_keeps_fractional_remainder(): void
    {
        // audit2-2 matrix: seedbonus x cost -> exact remainder
        self::assertSame('100.2', Decimal::sub('100.5', '0.3'));
        self::assertSame('99.7', Decimal::sub('100', '0.3'));
        self::assertSame('0.4', Decimal::sub('0.5', '0.1'));
        self::assertSame('0', Decimal::sub('99.9', '99.9'));
    }

    public function test_results_are_not_zero_padded(): void
    {
        // bc* with explicit scale pads the fraction ('100.2000000000');
        // the padding must not leak into string comparisons downstream.
        self::assertSame('100.2', Decimal::sub('100.5', '0.3'));
        self::assertSame('5', Decimal::add('2', '3'));
        self::assertSame('3600', Decimal::mul('1', '3600'));
    }

    public function test_add_and_mul_fractional(): void
    {
        self::assertSame('100.8', Decimal::add('100.5', '0.3'));
        self::assertSame('1.5', Decimal::mul('0.5', '3'));
    }
}
