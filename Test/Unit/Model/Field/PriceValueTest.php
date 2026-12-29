<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Field;

use Nebula\Form\Model\Field\PriceValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PriceValueTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string}>
     */
    public static function values(): array
    {
        return [
            'padded column value' => ['196.360000', '196.36'],
            'whole amount' => ['10.000000', '10.00'],
            'integer' => [10, '10.00'],
            'one decimal' => ['12.5', '12.50'],
            'extra precision is kept' => ['0.123400', '0.1234'],
            'large value keeps every digit' => ['12345678901234.567800', '12345678901234.5678'],
            'zero' => ['0.000000', '0.00'],
            'empty' => ['', ''],
            'missing' => [null, ''],
            'rejected input is shown back untouched' => ['12,50', '12,50'],
        ];
    }

    #[DataProvider('values')]
    public function testFormatsWithoutChangingTheAmount(mixed $value, string $expected): void
    {
        self::assertSame($expected, PriceValue::format($value));
    }
}
