<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Field;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Category\Image as CategoryImage;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Config\DataInterfaceFactory;
use Magento\Framework\Escaper;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;
use Nebula\Form\Block\EavForm;
use Nebula\Form\Model\Field\EavFieldRenderer;
use Nebula\Form\Model\Field\EavScope;
use Nebula\Form\Model\Field\FieldAclGuard;
use Nebula\Form\Model\Field\FieldNote;
use Nebula\Form\Model\Field\WysiwygRendererInterface;
use Nebula\Form\Model\FieldNamer;
use PHPUnit\Framework\TestCase;

/**
 * A store view field says where its value lives, and can go back to the default.
 */
class EavFieldRendererTest extends TestCase
{
    /**
     * @param array<string, string> $config store config by path
     */
    private function renderer(
        ?bool $inherits,
        string $scopeLabel = '[STORE VIEW]',
        array $config = [],
        ?CategoryImage $categoryImage = null
    ): EavFieldRenderer {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(static fn (string $path) => $config[$path] ?? null);

        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        $escaper->method('escapeJs')->willReturnArgument(0);

        $scope = $this->createStub(EavScope::class);
        $scope->method('label')->willReturn($scopeLabel);
        $scope->method('inheritsDefault')->willReturn($inherits);

        return new EavFieldRenderer(
            new FieldNamer(),
            $escaper,
            $this->createStub(WysiwygRendererInterface::class),
            $this->createStub(ResolverInterface::class),
            new FieldAclGuard($this->createStub(AuthorizationInterface::class)),
            $scope,
            $scopeConfig,
            new FieldNote($this->createStub(DataInterfaceFactory::class), $escaper),
            $categoryImage ?? $this->createStub(CategoryImage::class)
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function form(string $fieldType = 'text', bool $customRenderer = false, array $overrides = [], bool $isNew = false, bool $refilled = false): EavForm
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getAttributeCode')->willReturn('name');
        $attribute->method('getStoreLabel')->willReturn('Product Name');

        $form = $this->createStub(EavForm::class);
        $form->method('getFieldOverrides')->willReturn($overrides);
        $form->method('isFieldApplicable')->willReturn(true);
        $form->method('hasCustomRenderer')->willReturn($customRenderer);
        $form->method('renderCustomField')->willReturn('<div>custom</div>');
        $form->method('getAttribute')->willReturn($attribute);
        $form->method('getFieldType')->willReturn($fieldType);
        $form->method('getDefinition')->willReturn(['settings' => ['fieldPrefix' => 'product']]);
        $form->method('getFieldValue')->willReturn($isNew ? '' : 'Joust Duffle Bag');
        $form->method('isNewEntity')->willReturn($isNew);
        $form->method('startsWithDefault')->willReturn($isNew && !$refilled);
        $form->method('getEntityTypeCode')->willReturn('catalog_product');
        $form->method('getEntity')->willReturn($this->createStub(Product::class));

        return $form;
    }

    private function render(EavFieldRenderer $renderer, EavForm $form): string
    {
        return html_entity_decode(
            $renderer->render($form, 'name', $this->createStub(LayoutInterface::class)),
            ENT_QUOTES
        );
    }

    public function testAnEmptiedFieldOfARefusedNewRecordStaysEmpty(): void
    {
        $blank = $this->render($this->renderer(null), $this->form('text', false, ['default' => '7'], true));
        $refilled = $this->render($this->renderer(null), $this->form('text', false, ['default' => '7'], true, true));

        self::assertStringContainsString('"value":"7"', $blank);
        self::assertStringContainsString('"value":""', $refilled);
    }

    public function testADisabledImageFieldIsRenderedDisabled(): void
    {
        $html = $this->render($this->renderer(null), $this->form('image', false, ['disabled' => true]));

        self::assertStringContainsString('"disabled":true', $html);
    }

    public function testAnEnabledImageFieldIsRenderedEnabled(): void
    {
        $html = $this->render($this->renderer(null), $this->form('image'));

        self::assertStringContainsString('"disabled":false', $html);
    }

    public function testAnImageFieldRendersTheFocalSlotsOverItsStoredImage(): void
    {
        $form = $this->form('image');
        $form->method('getChildHtml')->willReturnCallback(
            static fn (string $alias) => '<div data-slot="' . $alias . '"></div>'
        );

        $html = $this->render($this->renderer(null), $form);

        self::assertStringContainsString(
            '<template x-if="currentAsset()"><div data-slot="image_preview_overlay"></div></template>',
            $html
        );
        self::assertStringContainsString(
            '<template x-if="currentAsset()"><div data-slot="image_focal_controls"></div></template>',
            $html
        );
    }

    public function testADisabledImageFieldLeavesTheFocalSlotsEmpty(): void
    {
        $form = $this->form('image', false, ['disabled' => true]);
        $form->method('getChildHtml')->willReturn('<div data-slot></div>');

        self::assertStringNotContainsString('data-slot', $this->render($this->renderer(null), $form));
    }

    /**
     * Core's category form hands the field [name => basename, url => media URL]. A bare stored filename
     * posted back as the url is read as a file inside the category dir and renamed to `_1`.
     */
    public function testAStoredCategoryImageIsRenderedAsItsNameAndMediaUrl(): void
    {
        $categoryImage = $this->createStub(CategoryImage::class);
        $categoryImage->method('getUrl')->willReturn('https://shop.test/media/catalog/category/beauty-41.webp');
        $form = $this->categoryImageForm('beauty-41.webp');

        $html = $this->render($this->renderer(null, categoryImage: $categoryImage), $form);

        self::assertStringContainsString('"value":"https://shop.test/media/catalog/category/beauty-41.webp"', $html);
        self::assertStringContainsString('"name":"beauty-41.webp"', $html);
    }

    public function testAStoredMediaPathIsNamedByItsBasename(): void
    {
        $categoryImage = $this->createStub(CategoryImage::class);
        $categoryImage->method('getUrl')->willReturn('https://shop.test/media/catalog/category/beauty-41.webp');
        $form = $this->categoryImageForm('/media/catalog/category/beauty-41.webp');

        $html = $this->render($this->renderer(null, categoryImage: $categoryImage), $form);

        self::assertStringContainsString('"name":"beauty-41.webp"', $html);
    }

    public function testACategoryWithoutAnImageRendersAnEmptyField(): void
    {
        $html = $this->render($this->renderer(null), $this->categoryImageForm(''));

        self::assertStringContainsString('"value":"","name":""', $html);
    }

    private function categoryImageForm(string $stored): EavForm
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getAttributeCode')->willReturn('image');
        $attribute->method('getStoreLabel')->willReturn('Image');

        $form = $this->createStub(EavForm::class);
        $form->method('getFieldOverrides')->willReturn([]);
        $form->method('isFieldApplicable')->willReturn(true);
        $form->method('hasCustomRenderer')->willReturn(false);
        $form->method('getAttribute')->willReturn($attribute);
        $form->method('getFieldType')->willReturn('image');
        $form->method('getDefinition')->willReturn(['settings' => ['fieldPrefix' => '']]);
        $form->method('getFieldValue')->willReturn($stored);
        $form->method('isNewEntity')->willReturn(false);
        $form->method('startsWithDefault')->willReturn(false);
        $form->method('getEntityTypeCode')->willReturn('catalog_category');
        $form->method('getEntity')->willReturn($this->createStub(Category::class));

        return $form;
    }

    public function testTheLabelCarriesTheScope(): void
    {
        $html = $this->render($this->renderer(null), $this->form());

        self::assertStringContainsString('<span class="nebula-form-row__scope">[STORE VIEW]</span>', $html);
    }

    public function testAnInheritedFieldPostsUseDefaultAndIsInert(): void
    {
        $html = $this->render($this->renderer(true), $this->form());

        self::assertStringContainsString('nebulaField_checkbox({"fieldName":"use_default[name]","value":true})', $html);
        self::assertStringContainsString('x-effect="$el.inert = value"', $html);
        // Still a live model: core ignores use_default for an attribute absent from the request.
        self::assertStringContainsString('"fieldName":"product[name]"', $html);
        self::assertStringContainsString('"disabled":false', $html);
    }

    /**
     * Core applies `use_default` only to an attribute in the POST and posts disabled fields itself, so a
     * field with the box keeps posting when a rule disables it.
     */
    public function testAFieldWithUseDefaultPostsWhileDisabled(): void
    {
        self::assertStringContainsString('"postsWhileDisabled":true', $this->render($this->renderer(true), $this->form()));
        self::assertStringContainsString('"postsWhileDisabled":true', $this->render($this->renderer(false), $this->form()));
    }

    public function testAFieldWithoutUseDefaultStillPostsNothingWhileDisabled(): void
    {
        self::assertStringNotContainsString('postsWhileDisabled', $this->render($this->renderer(null), $this->form()));
    }

    public function testAStoreOwnedFieldStartsUnticked(): void
    {
        $html = $this->render($this->renderer(false), $this->form());

        self::assertStringContainsString('"fieldName":"use_default[name]","value":false', $html);
    }

    public function testNoCheckboxWhereCoreOffersNone(): void
    {
        self::assertStringNotContainsString('use_default', $this->render($this->renderer(null), $this->form()));
    }

    public function testACustomRowIsLeftToItsRenderer(): void
    {
        self::assertSame('<div>custom</div>', $this->render($this->renderer(true), $this->form('text', true)));
    }

    public function testAnEnablingListAndHideReachTheDependency(): void
    {
        $html = $this->render($this->renderer(null), $this->form(overrides: [
            'disabledWhen' => ['field' => 'type_id', 'notIn' => ['simple', 'virtual'], 'hide' => true],
        ]));

        self::assertStringContainsString(
            'nebulaFieldDependency({"target":"product[name]","field":"product[type_id]","equals":"",'
            . '"notIn":["simple","virtual"],"hide":true})',
            $html
        );
    }

    public function testAnEqualsRuleCarriesNoListAndNoHide(): void
    {
        $html = $this->render($this->renderer(null), $this->form(overrides: [
            'disabledWhen' => ['field' => 'price_type', 'equals' => '0'],
        ]));

        self::assertStringContainsString(
            'nebulaFieldDependency({"target":"product[name]","field":"product[price_type]","equals":"0"})',
            $html
        );
    }

    public function testAHiddenFieldGetsNoCheckbox(): void
    {
        self::assertStringNotContainsString('use_default', $this->render($this->renderer(true), $this->form('hidden')));
    }

    /**
     * @param array<int, array{value: string, label: string}> $options what the attribute's source returns
     * @param bool $required
     * @return EavForm
     */
    private function selectForm(
        array $options,
        bool $required = false,
        mixed $value = '',
        bool $isNew = false,
        ?string $default = null,
        ?object $source = null,
        bool $followSource = true,
        array $overrides = []
    ): EavForm {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getAttributeCode')->willReturn('nebula_bundle_layout');
        $attribute->method('getStoreLabel')->willReturn('Bundle page layout');
        $attribute->method('getIsRequired')->willReturn($required);
        $attribute->method('getDefaultValue')->willReturn($default);
        if ($source !== null) {
            $attribute->method('getSource')->willReturn($source);
        }

        $form = $this->createStub(EavForm::class);
        $form->method('getFieldOverrides')->willReturn($overrides);
        $form->method('isFieldApplicable')->willReturn(true);
        $form->method('getAttribute')->willReturn($attribute);
        $form->method('getFieldType')->willReturn('select');
        $form->method('getAttributeOptions')->willReturn($options);
        $form->method('getDefinition')->willReturn(['settings' => ['fieldPrefix' => 'product', 'saveUrl' => $followSource ? 'catalog/product/save' : 'customer/index/save']]);
        $form->method('getFieldValue')->willReturn($value);
        $form->method('isNewEntity')->willReturn($isNew);
        $form->method('startsWithDefault')->willReturn($isNew);
        $form->method('getEntityTypeCode')->willReturn('catalog_product');
        $form->method('getEntity')->willReturn($this->createStub(Product::class));

        return $form;
    }

    /**
     * @param string $html
     * @return string the value the select's Alpine model starts with
     */
    private function startValue(string $html): string
    {
        preg_match('#nebulaField_select\((\{.*?\})\)"#s', $html, $m);
        return (string) (json_decode($m[1] ?? '{}', true)['value'] ?? '?');
    }

    /**
     * @param string $html
     * @return string[] each option's value and label, in order
     */
    private function selectOptions(string $html): array
    {
        preg_match_all('#<option value="([^"]*)">([^<]*)</option>#', $html, $m, PREG_SET_ORDER);
        return array_map(static fn (array $o) => $o[1] . '=' . $o[2], $m);
    }

    public function testASourceWithItsOwnEmptyOptionGetsNoSecondOne(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => '', 'label' => 'Use shop setting'],
            ['value' => 'a', 'label' => 'Layout A'],
        ]));

        self::assertSame(['=Use shop setting', 'a=Layout A'], $this->selectOptions($html));
    }

    /**
     * Core's select takes its caption only from a source row whose value is empty and never adds one
     * (`parseOptions()` in Magento_Ui's select.js), so a source without one offers no empty choice.
     * #409 kept the placeholder here; #420 follows core, which is what stops Visibility being blanked.
     */
    public function testASourceWithoutAnEmptyOptionOffersNoEmptyChoiceAsInCore(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => '0', 'label' => 'Together'],
            ['value' => '1', 'label' => 'Separately'],
        ], true, '1'));

        self::assertSame(['0=Together', '1=Separately'], $this->selectOptions($html));
        self::assertSame('1', $this->startValue($html));
        self::assertStringContainsString('data-validate="required"', $html);
    }

    public function testANewProductStartsAtTheAttributeDefaultAsCoreDoes(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => '1', 'label' => 'Not Visible Individually'],
            ['value' => '4', 'label' => 'Catalog, Search'],
        ], false, null, true, '4'));

        self::assertSame('4', $this->startValue($html));
    }

    public function testWithNoValueNoDefaultAndNoEmptyRowTheShownFirstOptionIsWhatPosts(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => '0', 'label' => 'Together'],
            ['value' => '1', 'label' => 'Separately'],
        ], true, null, true));

        self::assertSame('0', $this->startValue($html), 'A select with nothing empty shows its first option, so that must be the value.');
    }

    public function testASourceWithAnEmptyRowKeepsAnUnsetValueEmpty(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => '', 'label' => ' '],
            ['value' => '7', 'label' => 'Red'],
        ], false, null, true));

        self::assertSame('', $this->startValue($html));
        self::assertSame(['= ', '7=Red'], $this->selectOptions($html));
    }

    /**
     * Core shows a catalog Boolean attribute with "Use Config Settings" ticked when it has no value,
     * and its backend then stores 2 (Use config); the first option would have saved an explicit Yes.
     */
    public function testAnUnsetCatalogBooleanStartsAtUseConfigAsCoreSavesIt(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => 1, 'label' => 'Yes'],
            ['value' => 0, 'label' => 'No'],
            ['value' => 2, 'label' => 'Use config'],
        ], false, null, true, null, $this->createStub(\Magento\Catalog\Model\Product\Attribute\Source\Boolean::class)));

        self::assertSame('2', $this->startValue($html));
    }

    /**
     * Only a form that saves products follows core's product-form rule. The customer, category and mass
     * update forms share this renderer, and core's defaults there come from elsewhere (a new
     * customer's group from config), so they keep #409's placeholder and an empty start.
     */
    public function testAFormThatDoesNotSaveProductsKeepsThePlaceholderAndAnEmptyStart(): void
    {
        $html = $this->render($this->renderer(null), $this->selectForm([
            ['value' => '1', 'label' => 'General'],
            ['value' => '2', 'label' => 'Wholesale'],
        ], true, null, true, '1', null, false));

        self::assertSame(['=-- Please Select --', '1=General', '2=Wholesale'], $this->selectOptions($html));
        self::assertSame('', $this->startValue($html));
    }

    /**
     * Core starts a new product's `page_layout` from the default product layout setting, not the attribute
     * default (`Eav::getAttributeDefaultValue()`).
     */
    public function testANewProductStartsAtTheConfiguredDefaultOverTheAttributeDefault(): void
    {
        $layouts = [['value' => '', 'label' => 'No layout updates'], ['value' => '1column', 'label' => '1 column'], ['value' => 'product-full-width', 'label' => 'Product -- Full Width']];
        $config = ['web/default_layouts/default_product_layout' => '1column'];
        $overrides = ['defaultConfig' => 'web/default_layouts/default_product_layout'];

        $new = $this->render($this->renderer(null, '', $config), $this->selectForm($layouts, false, null, true, 'product-full-width', null, true, $overrides));
        self::assertSame('1column', $this->startValue($new));

        $saved = $this->render($this->renderer(null, '', $config), $this->selectForm($layouts, false, '', false, 'product-full-width', null, true, $overrides));
        self::assertSame('', $this->startValue($saved), 'a saved product keeps what it stored');
    }

    public function testWithNothingConfiguredANewProductFallsBackToTheAttributeDefault(): void
    {
        $layouts = [['value' => '', 'label' => 'No layout updates'], ['value' => '1column', 'label' => '1 column']];
        $html = $this->render($this->renderer(null), $this->selectForm($layouts, false, null, true, '1column', null, true, ['defaultConfig' => 'web/default_layouts/default_product_layout']));

        self::assertSame('1column', $this->startValue($html));
    }

    /**
     * Core fills a new product's SKU and meta fields from the name through `catalog/fields_masks/*`
     * (`General::customizeNameListeners()`, `allowImport` only while the product is new).
     */
    public function testANewRecordCarriesTheConfiguredMaskAndASavedOneDoesNot(): void
    {
        $renderer = $this->renderer(null, '', ['catalog/fields_masks/sku' => '{{name}}']);
        $overrides = ['maskConfig' => 'catalog/fields_masks/sku'];

        self::assertStringContainsString('"mask":"{{name}}"', $this->render($renderer, $this->form('text', false, $overrides, true)));
        self::assertStringNotContainsString('"mask"', $this->render($renderer, $this->form('text', false, $overrides, false)));
        self::assertStringNotContainsString('maskRefillsWhenCleared', $this->render($renderer, $this->form('text', false, $overrides, true)));

        self::assertStringNotContainsString(
            '"mask"',
            $this->render($renderer, $this->form('text', false, $overrides, true, true)),
            'emptied before a refused save'
        );

        $refilling = $overrides + ['maskRefillsWhenCleared' => true];
        self::assertStringContainsString('"maskRefillsWhenCleared":true', $this->render($renderer, $this->form('text', false, $refilling, true)));
    }

    /**
     * A required multiselect attribute is drawn by `searchable_multiselect.phtml`, which posts through its own
     * inputs; the snippet has to know it is required, or the form saves it empty where core refuses.
     */
    public function testARequiredMultiselectAttributeTellsItsPickerItIsRequired(): void
    {
        foreach ([true, false] as $required) {
            $attribute = $this->createStub(Attribute::class);
            $attribute->method('getAttributeCode')->willReturn('style_general');
            $attribute->method('getStoreLabel')->willReturn('Style');
            $attribute->method('getIsRequired')->willReturn($required);

            $form = $this->createStub(EavForm::class);
            $form->method('getFieldOverrides')->willReturn([]);
            $form->method('isFieldApplicable')->willReturn(true);
            $form->method('getAttribute')->willReturn($attribute);
            $form->method('getFieldType')->willReturn('multiselect');
            $form->method('getAttributeOptions')->willReturn([['value' => '4', 'label' => 'Base Layer']]);
            $form->method('getDefinition')->willReturn(['settings' => ['fieldPrefix' => 'product']]);
            $form->method('getFieldValue')->willReturn('');
            $form->method('getEntityTypeCode')->willReturn('catalog_product');
            $form->method('getEntity')->willReturn($this->createStub(Product::class));

            $data = [];
            $picker = $this->createMock(Template::class);
            $picker->method('setData')->willReturnCallback(function ($key, $value = null) use (&$data, $picker) {
                $data[$key] = $value;
                return $picker;
            });
            $picker->method('toHtml')->willReturn('');
            $layout = $this->createStub(LayoutInterface::class);
            $layout->method('createBlock')->willReturn($picker);

            $this->renderer(null)->render($form, 'style_general', $layout);

            self::assertSame($required, $data['required'] ?? null, $required ? 'required' : 'optional');
        }
    }

    /**
     * The snippet escapes its config into x-data itself; an escaped config arrives as `&amp;quot;`,
     * Alpine fails to parse `nebulaField_select(...)` and the field never posts.
     */
    public function testALongSelectHandsTheSnippetConfigThatParsesAsJson(): void
    {
        $options = array_map(static fn (int $i) => ['value' => (string) $i, 'label' => 'Block ' . $i], range(1, 13));
        /** @var array<string, mixed> $data */
        $data = [];
        $snippet = $this->createStub(Template::class);
        $snippet->method('setData')->willReturnCallback(function ($key, $value = null) use (&$data, $snippet) {
            $data[$key] = $value;
            return $snippet;
        });
        $snippet->method('toHtml')->willReturn('<searchable/>');
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('createBlock')->willReturn($snippet);

        $html = $this->renderer(null)->render($this->selectForm($options, false, '7'), 'name', $layout);

        self::assertStringContainsString('<searchable/>', $html);
        self::assertSame('7', json_decode((string) $data['config'], true, 512, JSON_THROW_ON_ERROR)['value']);
    }
}
