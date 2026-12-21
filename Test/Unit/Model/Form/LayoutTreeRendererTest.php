<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Form;

use Magento\Framework\Escaper;
use Magento\Framework\View\LayoutInterface;
use Nebula\Form\Block\EavForm;
use Nebula\Form\Model\Field\EavFieldRenderer;
use Nebula\Form\Model\Field\FieldNote;
use Nebula\Form\Model\Form\LayoutTreeRenderer;
use PHPUnit\Framework\TestCase;

/**
 * A section renders for a product type when something in it applies to that type, so a type
 * that gains tier_price through apply_to gets the tier price rows, and posts them back.
 */
class LayoutTreeRendererTest extends TestCase
{
    private const PRICING = [
        'id' => 'pricing',
        'type' => 'section',
        'label' => 'Pricing',
        'condition' => ['type_id' => ['notIn' => ['configurable']]],
        'children' => [
            ['type' => 'fields', 'fields' => ['price', 'cost']],
            ['type' => 'snippet', 'renderer' => 'snippet.special_price', 'attribute' => 'special_price'],
            ['type' => 'snippet', 'renderer' => 'snippet.tier_prices', 'attribute' => 'tier_price'],
        ],
    ];

    public function testGroupedWithTierPriceRendersOnlyTheTierPriceRows(): void
    {
        $html = $this->render('grouped', ['tier_price']);

        $this->assertStringContainsString('<tier-rows/>', $html);
        $this->assertStringNotContainsString('<special-price/>', $html);
        $this->assertStringNotContainsString('field:price', $html);
        $this->assertStringContainsString('Pricing', $html);
    }

    public function testTypeWithNothingApplicableRendersNoSection(): void
    {
        $this->assertSame('', $this->render('grouped', []));
    }

    public function testSimpleRendersFieldsAndBothSnippets(): void
    {
        $html = $this->render('simple', ['price', 'cost', 'special_price', 'tier_price']);

        $this->assertStringContainsString('field:price', $html);
        $this->assertStringContainsString('<special-price/>', $html);
        $this->assertStringContainsString('<tier-rows/>', $html);
    }

    public function testNotInExcludesTheListedTypeEvenWhenItsAttributesApply(): void
    {
        $this->assertSame('', $this->render('configurable', ['price', 'special_price', 'tier_price']));
    }

    public function testScalarAndListConditionsStillMatchExactly(): void
    {
        $node = ['type' => 'section', 'label' => 'X', 'fields' => ['price']];

        $this->assertNotSame('', $this->render('simple', ['price'], $node + ['condition' => ['type_id' => 'simple']]));
        $this->assertSame('', $this->render('bundle', ['price'], $node + ['condition' => ['type_id' => 'simple']]));
        $this->assertNotSame('', $this->render('bundle', ['price'], $node + ['condition' => ['type_id' => ['simple', 'bundle']]]));
    }

    public function testSectionPlacementsDrawAboveItsFields(): void
    {
        $node = ['type' => 'section', 'label' => 'Promotions', 'fields' => ['price'], 'placements' => [
            ['title' => 'Band', 'rows' => [['kind' => 'band']]],
            'not-a-placement',
        ]];

        $html = $this->render('simple', ['price'], $node);

        self::assertStringContainsString('<div class="nebula-placements"><figure>Band</figure></div><div class="nebula-form-fields">field:price', $html);
        self::assertSame('', $this->render('simple', [], $node));
    }

    public function testTabsPairEachButtonWithItsPanelByIdForTheValidator(): void
    {
        $node = ['type' => 'tabs', 'children' => [
            ['label' => 'General', 'fields' => ['price']],
            ['label' => 'Commerce', 'fields' => ['cost']],
        ]];

        $html = $this->render('simple', ['price', 'cost'], $node);

        self::assertStringContainsString('id="nebula-tabs-1-tab-0-button"', $html);
        self::assertStringContainsString('id="nebula-tabs-1-tab-1-panel" data-nebula-tab-panel="1" x-show="activeTab === 1"', $html);
    }

    public function testTabSectionAndAttributeGroupCarryTheirIdForADeepLink(): void
    {
        $node = ['type' => 'tabs', 'children' => [
            ['id' => 'general_tab', 'label' => 'General', 'children' => [
                ['id' => 'pricing', 'type' => 'section', 'label' => 'Pricing', 'fields' => ['price']],
            ]],
            ['label' => 'More', 'remainingGroups' => true],
        ]];

        $html = $this->render('simple', ['price'], $node, ['gift-options' => ['label' => 'Gift Options', 'attributes' => []]]);

        self::assertStringContainsString('id="nebula-tabs-1-tab-0-button" @click="activeTab = 0" data-nebula-section="general_tab"', $html);
        self::assertStringContainsString('data-nebula-tab-panel="0" data-nebula-section="general_tab"', $html);
        self::assertStringContainsString('<details class="nebula-panel mb-6" data-nebula-section="pricing"', $html);
        self::assertStringContainsString('id="nebula-attr-groups-2-tab-0-button" @click="activeAttrTab = 0" data-nebula-section="gift-options"', $html);
        self::assertStringContainsString('id="nebula-attr-groups-2-tab-0-panel" data-nebula-tab-panel="0" data-nebula-section="gift-options"', $html);
    }

    public function testATabWithoutAnIdGetsNoSectionAttribute(): void
    {
        $node = ['type' => 'tabs', 'children' => [['label' => 'General', 'fields' => ['price']]]];

        self::assertStringNotContainsString('data-nebula-section', $this->render('simple', ['price'], $node));
    }

    /**
     * @param string[] $applicable attribute codes that apply to the product type
     * @param array<string, mixed>|null $node
     * @param array<string, array<string, mixed>> $remainingGroups attribute groups no tab claimed
     */
    private function render(string $typeId, array $applicable, ?array $node = null, array $remainingGroups = []): string
    {
        $form = $this->createStub(EavForm::class);
        $form->method('getFieldValue')->willReturnCallback(
            static fn (string $field): ?string => $field === 'type_id' ? $typeId : null
        );
        $form->method('attributeAppliesToType')->willReturnCallback(
            static fn (string $code): bool => in_array($code, $applicable, true)
        );
        $form->method('translate')->willReturnArgument(0);
        $form->method('getRemainingAttributeGroups')->willReturn($remainingGroups);
        $form->method('renderSection')->willReturnCallback(
            static fn (array $snippet): string => match ($snippet['renderer']) {
                'snippet.special_price' => '<special-price/>',
                'snippet.tier_prices' => '<tier-rows/>',
                default => '',
            }
        );

        $fields = $this->createStub(EavFieldRenderer::class);
        $fields->method('render')->willReturnCallback(
            static fn (EavForm $block, string $code): string => in_array($code, $applicable, true) ? "field:$code" : ''
        );

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);

        $note = $this->createStub(FieldNote::class);
        $note->method('schematic')->willReturnCallback(
            static fn (array $placement): string => '<figure>' . ($placement['title'] ?? '') . '</figure>'
        );

        return (new LayoutTreeRenderer($fields, $escaper, $note))
            ->render($form, [$node ?? self::PRICING], $this->createStub(LayoutInterface::class));
    }
}
