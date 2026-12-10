<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class Money
{
    public static function of(BigDecimal|int|string $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value->toScale(2, RoundingMode::HALF_UP);
        }

        return BigDecimal::of((string) $value)->toScale(2, RoundingMode::HALF_UP);
    }

    public static function zero(): BigDecimal
    {
        return BigDecimal::zero()->toScale(2);
    }

    public static function format(BigDecimal|int|string $value): string
    {
        return (string) self::of($value);
    }
}
