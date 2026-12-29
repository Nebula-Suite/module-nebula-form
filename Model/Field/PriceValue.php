<?php

declare(strict_types=1);

namespace Nebula\Form\Model\Field;

/**
 * A stored price as a price input shows it.
 */
class PriceValue
{
    /**
     * Drop the column's padding zeros down to two decimals, leaving every significant digit.
     *
     * The dot stays in any locale: a number input accepts nothing else, and the save reads it as is.
     *
     * @param mixed $value
     * @return string
     */
    public static function format(mixed $value): string
    {
        $value = (string) ($value ?? '');
        if (preg_match('/^(-?\d+)(?:\.(\d*))?$/', $value, $parts) !== 1) {
            return $value;
        }

        return $parts[1] . '.' . str_pad(rtrim($parts[2] ?? '', '0'), 2, '0');
    }
}
