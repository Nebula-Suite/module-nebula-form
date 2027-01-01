<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Block;

use Magento\Framework\DataObject;
use Nebula\Form\Block\EavForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EavFormStartsWithDefaultTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $entity
     */
    #[DataProvider('records')]
    public function testOnlyAFieldNobodyFilledInStartsWithItsDefault(bool $isNew, ?array $entity, bool $expected): void
    {
        $form = $this->createPartialMock(EavForm::class, ['getEntity', 'isNewEntity']);
        $form->method('isNewEntity')->willReturn($isNew);
        $form->method('getEntity')->willReturn($entity === null ? null : new DataObject($entity));

        self::assertSame($expected, $form->startsWithDefault('color'));
    }

    /**
     * @return array<string, array{bool, array<string, mixed>|null, bool}>
     */
    public static function records(): array
    {
        return [
            'saved record' => [false, ['color' => ''], false],
            'blank new record' => [true, null, true],
            'new record with a preset empty value' => [true, ['color' => ''], true],
            'refused, field emptied' => [true, [EavForm::REFILLED => true, 'color' => ''], false],
            'refused, field not posted' => [true, [EavForm::REFILLED => true], true],
        ];
    }
}
