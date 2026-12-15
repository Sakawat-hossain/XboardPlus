<?php

namespace App\Support;

final class PaymentAmount
{
    /** Parse panel currency amounts into integer cents safely. */
    public static function minorUnits(mixed $value): int
    {
        if (is_float($value)) {
            if (!is_finite($value) || $value < 0) {
                throw new \InvalidArgumentException('Invalid payment amount');
            }
            $value = sprintf('%.2f', round($value, 2));
        }

        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A([0-9]{1,12})(?:\.([0-9]+))?\z/', (string) $value, $match)) {
            throw new \InvalidArgumentException('Invalid payment amount');
        }

        $fraction = $match[2] ?? '';
        if (trim(substr($fraction, 2), '0') !== '') {
            throw new \InvalidArgumentException('Payment amount has fractional minor units');
        }

        return ((int) $match[1] * 100) + (int) substr(str_pad($fraction, 2, '0'), 0, 2);
    }
}
