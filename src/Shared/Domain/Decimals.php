<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Shared\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * Decimal numbers kept as text, never as floats, such as an exchange rate: the
 * arithmetic a module needs on them without a math library of its own.
 *
 * Since module API 4.7.
 */
final class Decimals
{
    /**
     * The decimal in its shortest form, "25.100" as "25.1" and "007" as "7".
     *
     * @throws \InvalidArgumentException if $decimal is not a number
     */
    public static function shortest(string $decimal): string
    {
        return (string) self::of($decimal)->strippedOfTrailingZeros();
    }

    /**
     * Whether the decimal is above zero.
     *
     * @throws \InvalidArgumentException if $decimal is not a number
     */
    public static function isPositive(string $decimal): bool
    {
        return self::of($decimal)->isPositive();
    }

    /**
     * The decimal divided by a whole number, rounded half up to $scale places and
     * in its shortest form, such as a rate quoted per 100 units turned into one per unit.
     *
     * @param int<0, max> $scale
     *
     * @throws \InvalidArgumentException if $decimal is not a number or $divisor is zero
     */
    public static function dividedBy(string $decimal, int $divisor, int $scale): string
    {
        try {
            return (string) self::of($decimal)->dividedBy($divisor, $scale, RoundingMode::HalfUp)->strippedOfTrailingZeros();
        } catch (MathException $exception) {
            throw new \InvalidArgumentException($exception->getMessage(), $exception->getCode(), previous: $exception);
        }
    }

    /**
     * The decimal with at least $scale places, "25.14" with 3 as "25.140"; more places stay.
     *
     * @param int<0, max> $scale
     *
     * @throws \InvalidArgumentException if $decimal is not a number
     */
    public static function withPlaces(string $decimal, int $scale): string
    {
        $value = self::of($decimal);

        return (string) ($value->getScale() < $scale ? $value->toScale($scale) : $value);
    }

    private static function of(string $decimal): BigDecimal
    {
        try {
            return BigDecimal::of($decimal);
        } catch (MathException $exception) {
            throw new \InvalidArgumentException($exception->getMessage(), $exception->getCode(), previous: $exception);
        }
    }
}
