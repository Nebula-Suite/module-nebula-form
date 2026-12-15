<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Form;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use PHPUnit\Framework\TestCase;
use Nebula\Form\Model\Form\AllowedFieldsCollector;

/**
 * Covers the mass-assignment whitelist that Form\Save uses to filter
 * the request payload (P0-4). Each test pins a specific JSON shape we
 * actually ship in src/*\/view/adminhtml/form/.
 */
class AllowedFieldsCollectorTest extends TestCase
{
    public function testCollectsFlatFieldsArray(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'layout' => [
                ['type' => 'section', 'fields' => ['name', 'sku', 'price']],
            ],
        ]);

        sort($allowed);
        $this->assertSame(['name', 'price', 'sku'], $allowed);
    }

    public function testWalksNestedChildren(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'layout' => [
                [
                    'type' => 'row',
                    'children' => [
                        [
                            'type' => 'column',
                            'children' => [
                                ['type' => 'section', 'fields' => ['name', 'sku']],
                            ],
                        ],
                        [
                            'type' => 'column',
                            'children' => [
                                ['type' => 'section', 'fields' => ['price']],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        sort($allowed);
        $this->assertSame(['name', 'price', 'sku'], $allowed);
    }

    public function testIncludesOverrideKeysButSkipsRemoved(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'layout' => [
                ['type' => 'section', 'fields' => ['name']],
            ],
            'overrides' => [
                'fields' => [
                    'description' => ['type' => 'wysiwyg'],
                    'news_to_date' => ['$remove' => true],
                ],
            ],
        ]);

        sort($allowed);
        $this->assertSame(['description', 'name'], $allowed);
        $this->assertNotContains('news_to_date', $allowed);
    }

    public function testEavExpandsAllAttributesForEntityType(): void
    {
        $attribute1 = $this->createStub(AbstractAttribute::class);
        $attribute1->method('getAttributeCode')->willReturn('color');
        $attribute2 = $this->createStub(AbstractAttribute::class);
        $attribute2->method('getAttributeCode')->willReturn('size');

        $eav = $this->createMock(EavConfig::class);
        $eav->expects($this->once())
            ->method('getEntityAttributes')
            ->with('catalog_product')
            ->willReturn([$attribute1, $attribute2]);

        $collector = new AllowedFieldsCollector($eav);

        $allowed = $collector->collect([
            'type' => 'eav',
            'entity' => 'catalog_product',
            'layout' => [
                ['type' => 'section', 'fields' => ['name']],
            ],
        ]);

        sort($allowed);
        $this->assertSame(['color', 'name', 'size'], $allowed);
    }

    public function testNonEavFormDoesNotTouchEavConfig(): void
    {
        $eav = $this->createMock(EavConfig::class);
        $eav->expects($this->never())->method('getEntityAttributes');

        $collector = new AllowedFieldsCollector($eav);

        $collector->collect([
            'type' => 'form',
            'layout' => [
                ['type' => 'section', 'fields' => ['title']],
            ],
        ]);
    }

    public function testSwallowsEavConfigFailureGracefully(): void
    {
        $eav = $this->createStub(EavConfig::class);
        $eav->method('getEntityAttributes')
            ->willThrowException(new \RuntimeException('eav table missing'));

        $collector = new AllowedFieldsCollector($eav);

        $allowed = $collector->collect([
            'type' => 'eav',
            'entity' => 'catalog_product',
            'layout' => [
                ['type' => 'section', 'fields' => ['name']],
            ],
        ]);

        $this->assertSame(['name'], $allowed);
    }

    /**
     * The other dialect, and the reason it went unnoticed: every test above declares a `layout`,
     * because the collector only ever read one. A fieldsets form returned an EMPTY allowlist, so
     * `array_intersect_key` in Form\Save dropped the whole payload and the save reported success
     * having written nothing — the worst shape a bug can take, since there is no error to chase.
     */
    public function testCollectsFieldsetFieldKeys(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'fieldsets' => [
                'general' => [
                    'label' => 'General',
                    'fields' => [
                        'title' => ['type' => 'text'],
                        'identifier' => ['type' => 'text'],
                    ],
                ],
                'content' => [
                    'fields' => [
                        'content' => ['type' => 'wysiwyg'],
                    ],
                ],
            ],
        ]);

        sort($allowed);
        $this->assertSame(['content', 'identifier', 'title'], $allowed);
    }

    /**
     * Both dialects in one definition is legal — `FieldsetLayoutBuilder` exists because the
     * renderer accepts either — so the allowlist is their union, not whichever is read first.
     */
    public function testUnionsBothDialects(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'layout' => [
                ['type' => 'section', 'fields' => ['name']],
            ],
            'fieldsets' => [
                'general' => ['fields' => ['title' => ['type' => 'text']]],
            ],
        ]);

        sort($allowed);
        $this->assertSame(['name', 'title'], $allowed);
    }

    /**
     * A fieldset that renders through a snippet declares no `fields` at all, and must contribute
     * nothing rather than an empty-string key that would then whitelist `''`.
     */
    public function testFieldsetWithNoFieldsContributesNothing(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'fieldsets' => [
                'preview' => ['label' => 'Preview', 'renderer' => 'snippet.theme_preview'],
                'general' => ['fields' => ['title' => ['type' => 'text']]],
            ],
        ]);

        $this->assertSame(['title'], $allowed);
    }

    /**
     * `"fields": {"0": {…}}` in JSON decodes to the INT key 0 in PHP, which is not a field name
     * any payload can carry. Whitelisting it would put a meaningless entry in the allowlist.
     */
    public function testNumericFieldsetKeyIsNotWhitelisted(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));

        $allowed = $collector->collect([
            'fieldsets' => [
                'general' => ['fields' => [0 => ['type' => 'text'], 'title' => ['type' => 'text']]],
            ],
        ]);

        $this->assertSame(['title'], $allowed);
    }

    public function testEmptyDefinitionReturnsEmptyArray(): void
    {
        $collector = new AllowedFieldsCollector($this->createStub(EavConfig::class));
        $this->assertSame([], $collector->collect([]));
    }
}
