<?php

declare(strict_types=1);

namespace Nebula\Form\Model\Field;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Category\Image as CategoryImage;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\ScopeInterface;
use Nebula\Form\Block\EavForm;
use Nebula\Form\Model\FieldNamer;

/**
 * Renders a single EAV attribute field as the Alpine-model-backed control.
 *
 * Extracted out of eav/form.phtml so the template becomes pure composition.
 * Every code path routes through Alpine `nebulaField_<type>` components —
 * NO hidden business-data inputs are emitted by this renderer.
 */
class EavFieldRenderer
{
    /** @var string */
    private const INPUT_CLASS = 'nebula-control';
    private const SEARCHABLE_SELECT_MIN_OPTIONS = 12;

    /** `Magento\Catalog\Model\Product\Attribute\Source\Boolean::VALUE_USE_CONFIG`, which its backend stores for Use Config Settings. */
    private const CATALOG_BOOLEAN_USE_CONFIG = '2';

    private const SAVE_REWRITES_HISTORY = 'catalog/seo/save_rewrites_history';

    private const PRODUCT_SAVE_URL = 'catalog/product/save';

    public function __construct(
        private readonly FieldNamer $fieldNamer,
        private readonly Escaper $escaper,
        private readonly WysiwygRendererInterface $wysiwygRenderer,
        private readonly \Magento\Framework\Locale\ResolverInterface $localeResolver,
        private readonly FieldAclGuard $fieldAclGuard,
        private readonly EavScope $eavScope,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly FieldNote $fieldNote,
        private readonly CategoryImage $categoryImage
    ) {
    }

    /**
     * Whether a form's selects offer only their source's rows and start where core's product form does.
     *
     * Derived from what the form saves rather than a per-file setting, so every product layout,
     * including one another module adds, gets the rule and none can forget it.
     *
     * @param array<string, mixed> $definition Form definition
     * @return bool
     */
    public static function selectsFollowSource(array $definition): bool
    {
        return ($definition['settings']['saveUrl'] ?? null) === self::PRODUCT_SAVE_URL;
    }

    /**
     * Render one EAV attribute field. Returns empty string if the field is
     * skipped (removed by override, not applicable to entity type, etc.).
     *
     * @param EavForm $block
     * @param string $attrCode
     * @param LayoutInterface $layout
     * @return string
     */
    public function render(EavForm $block, string $attrCode, LayoutInterface $layout): string
    {
        $attribute = $block->getAttribute($attrCode);

        // A custom renderer may own a composite row (the "Set Product as New" dates), which
        // one attribute's flag cannot speak for, and a hidden field has nothing to show.
        $inherits = $attribute === null
            || $block->hasCustomRenderer($attrCode)
            || $block->getFieldType($attribute) === 'hidden'
                ? null
                : $this->eavScope->inheritsDefault($block->getEntityTypeCode(), $block->getEntity(), $attribute);

        $html = $this->renderField($block, $attrCode, $layout, $inherits !== null);

        if ($html !== '' && $attrCode === 'url_key') {
            $html .= $this->permanentRedirect($block);
        }

        return $html === '' || $inherits === null ? $html : $this->withUseDefault($html, $attrCode, $inherits);
    }

    /**
     * Render a field that is no attribute, with the markup, scripts and validation of the attribute fields.
     *
     * Takes `type` (text, textarea, select, multiselect, checkbox or date), `name`, `path`, `value`, `label`,
     * `note`, `required`, `validationClass`, `disabled`, and by type `options`, `trueValue`,
     * `falseValue` and `datePattern`, the ICU pattern a date posts in.
     * `useDefault` holds the `code` and start `value` of a "Use Default Value" checkbox, or null. A disabled
     * field posts its value, as core's form components do.
     *
     * @param array<string, mixed> $field
     * @param LayoutInterface $layout
     * @return string
     */
    public function renderPlain(array $field, LayoutInterface $layout): string
    {
        $type = (string) $field['type'];
        $label = (string) $field['label'];
        $options = (array) ($field['options'] ?? []);
        $isRequired = !empty($field['required']);
        $fieldId = $this->fieldNamer->domId(str_replace('.', '-', (string) $field['path']), 'nebula-plain');
        $noteHtml = $this->fieldNote->html((string) ($field['note'] ?? ''), null, $fieldId);

        if ($type === 'multiselect') {
            // Posted first, so an empty choice arrives as an empty string and any choice replaces it.
            $html = '<input type="hidden" name="' . $this->escaper->escapeHtmlAttr((string) $field['name']) . '" value="">'
                . $this->multiselectRow(
                    $layout,
                    (string) $field['name'],
                    $options,
                    (array) $field['value'],
                    $label,
                    $noteHtml,
                    $isRequired
                );
            if (!empty($field['disabled'])) {
                $html = '<div inert class="opacity-60">' . $html . '</div>';
            }
        } else {
            $config = array_filter([
                'fieldName' => $field['name'],
                'value' => $field['value'],
                'label' => $label,
                'required' => $isRequired,
                'validation' => $this->buildValidationConfig($type, $isRequired, $label),
                'disabled' => !empty($field['disabled']),
                'postsWhileDisabled' => true,
                'trueValue' => $field['trueValue'] ?? null,
                'falseValue' => $field['falseValue'] ?? null,
                'options' => $type === 'select' ? $this->encodeOptions($options) : null,
                'locale' => $type === 'date' ? str_replace('_', '-', (string) $this->localeResolver->getLocale()) : null,
                'datePattern' => $field['datePattern'] ?? null,
            ], static fn (mixed $value): bool => $value !== null);
            $html = $this->renderFieldShell(
                $type,
                $fieldId,
                $label,
                $isRequired,
                $noteHtml,
                $config,
                $this->buildValidateAttr($this->buildValidationConfig($type, $isRequired, $label)),
                $options,
                '',
                (string) ($field['validationClass'] ?? ''),
                '',
                true,
                $layout
            );
        }

        return empty($field['useDefault'])
            ? $html
            : $this->withUseDefault($html, (string) $field['useDefault']['code'], (bool) $field['useDefault']['value']);
    }

    /**
     * Core's "Use Default Value" checkbox under a store view field.
     *
     * The field keeps posting its value while inherited, and is made inert rather than
     * disabled: core's AttributeFilter only acts on `use_default[<code>]` for an attribute
     * whose value is in the request, and a disabled Nebula field posts nothing.
     *
     * @param string $html
     * @param string $attrCode
     * @param bool $inherits
     * @return string
     */
    private function withUseDefault(string $html, string $attrCode, bool $inherits): string
    {
        $config = $this->jsonConfig(['fieldName' => 'use_default[' . $attrCode . ']', 'value' => $inherits]);

        return '<div x-data="nebulaField_checkbox(' . $config . ')">'
            . '<div x-effect="$el.inert = value" :class="value && \'opacity-60\'">' . $html . '</div>'
            . '<div class="grid grid-cols-3 gap-4 pb-4"><div></div><div class="col-span-2">'
            . '<label class="nebula-inline-control">'
            . '<input type="checkbox" x-model="value" class="nebula-checkbox">'
            . '<span class="nebula-inline-control__label">'
            . $this->escaper->escapeHtml((string) __('Use Default Value'))
            . '</span></label></div></div></div>';
    }

    /**
     * A store config value a field definition names, for the current store as core's product modifiers read
     * it. Null when no path is named or nothing is configured.
     *
     * @param mixed $path
     */
    private function configValue(mixed $path): ?string
    {
        if (!is_string($path) || $path === '') {
            return null;
        }
        $value = $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);

        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Core's "Create Permanent Redirect for old URL" checkbox under an existing entity's URL key.
     *
     * Core keeps the old URL as a 301 only when `url_key_create_redirect` is posted and truthy, so a form
     * without the box renamed every product and category with no redirect. Ticked, it posts the stored key,
     * as core's valueMap does; it starts from the store's "Create Permanent Redirect for URLs if URL Key
     * Changed" setting. A root category has no URL of its own, and core offers no box there.
     *
     * @param EavForm $block
     * @return string
     */
    private function permanentRedirect(EavForm $block): string
    {
        $entity = $block->getEntity();
        if ($block->isNewEntity() || $entity === null) {
            return '';
        }
        if ($block->getEntityTypeCode() === 'catalog_category' && (int) $entity->getData('level') === 1) {
            return '';
        }

        $config = $this->jsonConfig([
            'fieldName' => $this->fieldNamer->name(
                'url_key_create_redirect',
                $block->getDefinition()['settings']['fieldPrefix'] ?? null
            ),
            'value' => $this->scopeConfig->isSetFlag(
                self::SAVE_REWRITES_HISTORY,
                ScopeInterface::SCOPE_STORE,
                (int) $entity->getData('store_id')
            ),
            'trueValue' => (string) $block->getFieldValue('url_key'),
            'falseValue' => '',
        ]);

        return '<div class="grid grid-cols-3 gap-4 pb-4" x-data="nebulaField_checkbox(' . $config . ')">'
            . '<div></div><div class="col-span-2">'
            . '<label class="nebula-inline-control nebula-inline-control--wrap">'
            . '<input type="checkbox" x-model="value" class="nebula-checkbox">'
            . '<span class="nebula-inline-control__label">'
            . $this->escaper->escapeHtml((string) __('Create Permanent Redirect for old URL'))
            . '</span></label></div></div>';
    }

    /**
     * @param EavForm $block
     * @param string $attrCode
     * @param LayoutInterface $layout
     * @param bool $hasUseDefault The field carries "Use Default Value", so it posts even while a rule
     *                            disables it: core applies `use_default` only to an attribute in the POST.
     * @return string
     */
    private function renderField(EavForm $block, string $attrCode, LayoutInterface $layout, bool $hasUseDefault = false): string
    {
        $overrides = $block->getFieldOverrides($attrCode);

        if (!empty($overrides['$remove'])) {
            return '';
        }

        if (!$block->isFieldApplicable($attrCode)) {
            return '';
        }

        /*
         * Field-level ACL. Omitted rather than disabled: a disabled control still
         * renders the value, and the point of withholding price from a content
         * role is that it is not their business to read as a number they might
         * transcribe. It also sidesteps D28 — a required field disabled by a rule
         * blocked its whole form — because an omitted field submits nothing and
         * validates nothing.
         *
         * This is half the gate. The POST is guarded independently by
         * Nebula\Roles\Plugin\ProtectProductAttributes, which diffs the
         * same attributes; hiding a field has never stopped anyone posting one.
         */
        if (!$this->fieldAclGuard->isEditable($attrCode)) {
            return '';
        }

        if ($block->hasCustomRenderer($attrCode)) {
            return $block->renderCustomField($attrCode);
        }

        $attribute = $block->getAttribute($attrCode);

        if ($attribute === null) {
            return '';
        }

        $fieldType = $block->getFieldType($attribute);

        if ($fieldType === 'skip') {
            return '';
        }

        $fieldPrefix = $block->getDefinition()['settings']['fieldPrefix'] ?? null;
        $fieldName = $this->fieldNamer->name($attrCode, $fieldPrefix);
        $fieldId = $this->fieldNamer->domId($attrCode, 'nebula-eav');
        $fieldValue = $block->getFieldValue($attrCode);
        $startsWithDefault = $block->startsWithDefault($attrCode);

        // A new record has no stored value, and for some attributes empty is
        // not the same as the default: a new bundle is dynamically priced in
        // stock Magento (`price_type` defaults to 0), and reading empty made
        // the form open on the opposite answer. Opt-in per field rather than
        // reading every attribute's `default_value`, which would change what
        // every EAV create screen opens with. The one exception is a select on
        // a form that saves products (see `selectsFollowSource()`): there
        // `selectStartValue()` reads the default, as core's product form does.
        if (($fieldValue === null || $fieldValue === '') && isset($overrides['default']) && $startsWithDefault) {
            $fieldValue = $overrides['default'];
        }

        // Core's product form starts some fields from store config rather than the attribute default:
        // `page_layout` from the default product layout (`Eav::getAttributeDefaultValue()`).
        $configDefault = $startsWithDefault ? $this->configValue($overrides['defaultConfig'] ?? null) : null;
        if (($fieldValue === null || $fieldValue === '') && $configDefault !== null) {
            $fieldValue = $configDefault;
        }

        if (is_array($fieldValue) && $fieldType !== 'multiselect' && $fieldType !== 'image') {
            $fieldValue = implode(',', $fieldValue);
        }

        $label = (string) ($attribute->getStoreLabel() ?: $attribute->getFrontendLabel() ?: $attrCode);
        // A form definition may relabel a field (e.g. the category `image` attribute, whose
        // EAV label is just "Image", shown as "Category Image").
        if (!empty($overrides['label'])) {
            $label = (string) $overrides['label'];
        }
        $isRequired = (bool) $attribute->getIsRequired();
        $noteHtml = $this->fieldNote->html(
            $this->fieldNote->text($block, $attrCode, $attribute, $overrides),
            $overrides['placement'] ?? null,
            $fieldId
        );
        $scopeLabel = $this->eavScope->label($block->getEntityTypeCode(), $attribute);

        if ($attribute->getFrontendInput() === 'price') {
            $fieldValue = PriceValue::format($fieldValue);
        }

        if ($fieldType === 'hidden') {
            // The only "hidden" allowed: it's an explicit opt-in by attribute
            // config — still routed through the model layer via the hidden field.
            return $this->renderHiddenModel($fieldName, (string) ($fieldValue ?? ''));
        }

        if ($fieldType === 'multiselect') {
            return $this->renderMultiselect($block, $layout, $attribute, $attrCode, $fieldName, $fieldValue, $label, $noteHtml, $isRequired, $scopeLabel);
        }

        // `disabled` / `disableOnEdit` were read by the simple form block and
        // ignored here, so a field option that looked like a form-engine feature
        // only worked on half the forms. A bundle's `price_type` is the case
        // that needs it: core disables it once the product exists, because
        // switching a saved bundle between dynamic and fixed changes what its
        // stored price means.
        $isDisabled = !empty($overrides['disabled'])
            || (!empty($overrides['disableOnEdit']) && !$block->isNewEntity());

        if ($fieldType === 'image') {
            $uploadRoute = (string) ($overrides['uploadUrl'] ?? 'catalog/category_image/upload');

            $fieldValue = $this->storedImageValue($block->getEntity(), $attrCode, $fieldValue);

            return $this->renderImage($block, $fieldId, $fieldName, $fieldValue, $uploadRoute, $label, $isRequired, $noteHtml, $scopeLabel, $isDisabled);
        }

        $validationConfig = $this->buildValidationConfig($fieldType, $isRequired, $label);
        $validateAttr = $this->buildValidateAttr($validationConfig);
        // The attribute's own "Input Validation" is emitted as Magento's own
        // classes and translated client-side, by the one map that also reads
        // the config page's markup. Passing it through rather than translating
        // it here is what keeps that map single — see OPEN-WAVES D23.
        $validationClass = trim((string) $attribute->getFrontendClass());

        $selectsFollowSource = self::selectsFollowSource($block->getDefinition());
        if ($fieldType === 'select' && $selectsFollowSource) {
            $fieldValue = $this->selectStartValue(
                $fieldValue,
                $block->getAttributeOptions($attribute),
                $startsWithDefault ? ($configDefault ?? $attribute->getDefaultValue()) : null,
                $this->isCatalogBoolean($attribute)
            );
        }

        $config = [
            'fieldName' => $fieldName,
            'value' => $this->encodeValue($fieldType, $fieldValue),
            'label' => $label,
            'required' => $isRequired,
            'validation' => $validationConfig,
            'disabled' => $isDisabled,
        ];

        if ($hasUseDefault) {
            $config['postsWhileDisabled'] = true;
        }

        // A new product's SKU and meta fields follow the name through `catalog/fields_masks/*`
        // (`General::customizeNameListeners()`) until the admin types their own. One emptied before a refused
        // save stays empty.
        $followsMask = $startsWithDefault || ($block->isNewEntity() && (string) $fieldValue !== '');
        $mask = $followsMask ? $this->configValue($overrides['maskConfig'] ?? null) : null;
        if ($mask !== null) {
            $config['mask'] = $mask;
            if (!empty($overrides['maskRefillsWhenCleared'])) {
                $config['maskRefillsWhenCleared'] = true;
            }
        }

        if ($fieldType === 'toggle' || $fieldType === 'checkbox') {
            // A boolean attribute whose stored value runs the other way to its
            // label: `price_type` is 0 for dynamic and is labelled "Dynamic
            // Price", so a switch showing the raw value reads backwards.
            if (isset($overrides['trueValue'])) {
                $config['trueValue'] = (string) $overrides['trueValue'];
                $config['value'] = (string) ($fieldValue ?? '') === $config['trueValue'];
            }

            if (isset($overrides['falseValue'])) {
                $config['falseValue'] = (string) $overrides['falseValue'];
            }
        }

        if ($fieldType === 'select') {
            $config['options'] = $this->encodeOptions($block->getAttributeOptions($attribute));
        }

        if ($fieldType === 'number') {
            $config['step'] = $attribute->getFrontendInput() === 'price' ? 0.01 : 1;
        }

        if ($fieldType === 'date') {
            // The submitted value is the admin locale's numeric date, not the
            // ISO one the input holds — see field/date.phtml for why.
            $config['locale'] = str_replace('_', '-', (string) $this->localeResolver->getLocale());
        }

        return $this->renderFieldShell(
            $fieldType,
            $fieldId,
            $label,
            $isRequired,
            $noteHtml,
            $config,
            $validateAttr,
            $block->getAttributeOptions($attribute),
            $this->dependencyAttr($overrides, $fieldName, $fieldPrefix),
            $validationClass,
            $scopeLabel,
            $selectsFollowSource,
            $layout
        );
    }

    /**
     * `disabledWhen`: this field is disabled while another holds a given value.
     *
     * Implemented here as well as in `field/_row.phtml` because the EAV form
     * builds its own row markup rather than going through that partial — a
     * field option that worked on one of the two form blocks would be a
     * coincidence, not a capability.
     *
     * @param array<string, mixed> $overrides
     */
    private function dependencyAttr(array $overrides, string $fieldName, ?string $fieldPrefix): string
    {
        $source = (string) ($overrides['disabledWhen']['field'] ?? '');

        if ($source === '') {
            return '';
        }

        $config = $this->jsonConfig(array_filter([
            'target' => $fieldName,
            'field' => $this->fieldNamer->name($source, $fieldPrefix),
            'equals' => (string) ($overrides['disabledWhen']['equals'] ?? ''),
            'notIn' => isset($overrides['disabledWhen']['notIn'])
                ? array_map('strval', (array) $overrides['disabledWhen']['notIn'])
                : null,
            'hide' => !empty($overrides['disabledWhen']['hide']) ?: null,
        ], static fn ($value) => $value !== null));

        return ' x-data="nebulaFieldDependency(' . $config . ')"';
    }

    /**
     * Field shell: label + input wrapper + note. Routes through Alpine
     * `nebulaField_<type>` components that auto-register with nebulaModels.
     */
    private function renderFieldShell(
        string $fieldType,
        string $fieldId,
        string $label,
        bool $isRequired,
        string $noteHtml,
        array $config,
        string $validateAttr,
        array $rawOptions,
        string $dependencyAttr = '',
        string $validationClass = '',
        string $scopeLabel = '',
        bool $followSource = false,
        ?LayoutInterface $layout = null
    ): string {
        $required = $isRequired ? '<span class="nebula-req">*</span>' : '';
        $json = $this->jsonConfig($config);

        $input = match ($fieldType) {
            'text', 'password', 'email' => $this->renderTextInput($fieldId, $fieldType, $json, $validateAttr, $validationClass),
            'textarea' => $this->renderTextareaInput($fieldId, $json, $validateAttr, $validationClass),
            'wysiwyg' => $this->wysiwygRenderer->render(
                $fieldId,
                (string) $config['fieldName'],
                (string) $config['value'],
                $json,
                $validateAttr,
                self::INPUT_CLASS
            ),
            'select' => $layout !== null && self::isSearchable($rawOptions)
                ? $this->renderSearchableSelect($layout, $fieldId, $label, $config, $rawOptions, $followSource)
                : $this->renderSelectInput($fieldId, $json, $validateAttr, $rawOptions, $validationClass, $followSource),
            'toggle' => $this->renderToggleInput($fieldId, $json, $label),
            'checkbox' => $this->renderCheckboxInput($fieldId, $json, $label),
            'date' => $this->renderDateInput($fieldId, $json, $validateAttr, $validationClass),
            'number' => $this->renderNumberInput($fieldId, $json, $validateAttr, $validationClass),
            'color' => $this->renderColorInput($fieldId, $json),
            default => $this->renderTextInput($fieldId, 'text', $json, $validateAttr, $validationClass),
        };

        return '<div class="grid grid-cols-3 gap-4 py-4"' . $dependencyAttr . '>'
            . '<label for="' . $this->escaper->escapeHtmlAttr($fieldId) . '" class="nebula-form-row__label">'
            . $this->escaper->escapeHtml($label) . ' ' . $required . $this->scopeLabelHtml($scopeLabel)
            . '</label>'
            . '<div class="col-span-2">' . $input . $noteHtml . '</div>'
            . '</div>';
    }

    private function renderTextInput(
        string $fieldId,
        string $type,
        string $json,
        string $validateAttr,
        string $validationClass = ''
    ): string {
        return '<div x-data="nebulaField_text(' . $json . ')">'
            . '<input type="' . $this->escaper->escapeHtmlAttr($type) . '"'
            . ' id="' . $this->escaper->escapeHtmlAttr($fieldId) . '"'
            . ' x-model="value"'
            . ' :disabled="disabled"'
            . $validateAttr
            . ' class="' . $this->inputClass($validationClass) . '">'
            . '</div>';
    }

    private function renderTextareaInput(
        string $fieldId,
        string $json,
        string $validateAttr,
        string $validationClass = ''
    ): string {
        return '<div x-data="nebulaField_textarea(' . $json . ')">'
            . '<textarea id="' . $this->escaper->escapeHtmlAttr($fieldId) . '"'
            . ' x-model="value" rows="5"'
            . ' :disabled="disabled"'
            . $validateAttr
            . ' class="' . $this->inputClass($validationClass) . '"></textarea>'
            . '</div>';
    }

    /**
     * The value a select starts with, as core's product form would show and post it: the stored
     * value; on a new entity the attribute's default; with neither, "Use config" for a catalog
     * Boolean (core ticks Use Config Settings and saves 2), else empty when the source offers an
     * empty row, else the first option, which is what the browser shows.
     *
     * @param mixed $value the stored value
     * @param array<int, mixed> $options the source's rows
     * @param mixed $default the attribute default, only on a new entity
     * @param bool $catalogBoolean whether the source is the catalog Boolean with its Use config row
     * @return mixed
     */
    private function selectStartValue(mixed $value, array $options, mixed $default, bool $catalogBoolean): mixed
    {
        if ($value !== null && $value !== '') {
            return $value;
        }
        if ($default !== null && $default !== '') {
            return $default;
        }
        if ($catalogBoolean) {
            return self::CATALOG_BOOLEAN_USE_CONFIG;
        }
        if (!SelectPlaceholder::needed($options)) {
            return '';
        }
        foreach ($options as $option) {
            $optVal = is_array($option) ? ($option['value'] ?? null) : $option;
            if (!is_array($optVal) && $optVal !== null) {
                return (string) $optVal;
            }
        }
        return $value;
    }

    /**
     * By name, so this generic EAV renderer takes no dependency on Magento_Catalog.
     *
     * @param AbstractAttribute $attribute
     * @return bool
     */
    private function isCatalogBoolean(AbstractAttribute $attribute): bool
    {
        try {
            return is_a($attribute->getSource(), 'Magento\\Catalog\\Model\\Product\\Attribute\\Source\\Boolean');
        } catch (\Throwable) {
            return false;
        }
    }

    private function renderSelectInput(
        string $fieldId,
        string $json,
        string $validateAttr,
        array $rawOptions,
        string $validationClass = '',
        bool $followSource = false
    ): string {
        // On a form that follows core's product form, exactly the source's rows (#420); elsewhere a
        // placeholder unless the source already has an empty row (#409).
        $options = !$followSource && SelectPlaceholder::needed($rawOptions)
            ? '<option value="">' . $this->escaper->escapeHtml((string) __('-- Please Select --')) . '</option>'
            : '';

        foreach ($rawOptions as $option) {
            $optVal = is_array($option) ? ($option['value'] ?? '') : $option;
            $optLabel = is_array($option) ? ($option['label'] ?? '') : $option;

            if (is_array($optVal)) {
                continue;
            }

            $options .= '<option value="' . $this->escaper->escapeHtmlAttr((string) $optVal) . '">'
                . $this->escaper->escapeHtml((string) $optLabel)
                . '</option>';
        }

        return '<div x-data="nebulaField_select(' . $json . ')">'
            . '<select id="' . $this->escaper->escapeHtmlAttr($fieldId) . '" x-model="value"'
            . ' :disabled="disabled"'
            . $validateAttr
            . ' class="' . $this->inputClass($validationClass) . '">' . $options . '</select>'
            . '</div>';
    }

    /**
     * Whether a select has too many flat options to scan in a native list.
     *
     * @param array<mixed> $rawOptions
     */
    private static function isSearchable(array $rawOptions): bool
    {
        foreach ($rawOptions as $option) {
            if (is_array($option) && (is_array($option['value'] ?? null) || !empty($option['group']))) {
                return false;
            }
        }

        return count($rawOptions) > self::SEARCHABLE_SELECT_MIN_OPTIONS;
    }

    /**
     * Render a long flat select as the searchable_select snippet, which escapes its config itself.
     *
     * @param LayoutInterface $layout
     * @param string $fieldId
     * @param string $label
     * @param array<string, mixed> $config
     * @param array<mixed> $rawOptions
     * @param bool $followSource
     * @return string
     */
    private function renderSearchableSelect(
        LayoutInterface $layout,
        string $fieldId,
        string $label,
        array $config,
        array $rawOptions,
        bool $followSource
    ): string {
        $options = !$followSource && SelectPlaceholder::needed($rawOptions) ? [['value' => '', 'label' => '']] : [];
        foreach ($rawOptions as $option) {
            $options[] = [
                'value' => (string) (is_array($option) ? ($option['value'] ?? '') : $option),
                'label' => (string) (is_array($option) ? ($option['label'] ?? '') : $option),
            ];
        }

        /** @var Template $renderer */
        $renderer = $layout->createBlock(Template::class);
        $renderer->setData('module_name', 'Nebula_Component');
        $renderer->setTemplate('Nebula_Component::snippet/searchable_select.phtml');
        $renderer->setData('config', (string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $renderer->setData('field_id', $fieldId);
        $renderer->setData('label', $label);
        $renderer->setData('options', $options);
        $renderer->setData('placeholder', (string) __('Search...'));

        return $renderer->toHtml();
    }

    private function renderToggleInput(string $fieldId, string $json, string $label): string
    {
        $ariaLabel = $this->escaper->escapeHtmlAttr((string) __('Toggle %1', $label));

        // Same switch as field/toggle.phtml: the track and knob style off aria-checked,
        // so no :class pairs are needed on either. Only the Yes/No text needs a bound
        // class, being a sibling of the button rather than a descendant.
        return '<div class="nebula-inline-control" x-data="nebulaField_toggle(' . $json . ')">'
            . '<button type="button" @click="value = !value"'
            . ' class="nebula-switch"'
            . ' aria-label="' . $ariaLabel . '" title="' . $ariaLabel . '"'
            . ' role="switch" :aria-checked="value" :disabled="disabled">'
            . '</button>'
            . '<span class="nebula-switch-label" :class="value && \'nebula-switch-label--on\'"'
            . ' x-text="value ? \'' . $this->escaper->escapeJs((string) __('Yes'))
            . '\' : \'' . $this->escaper->escapeJs((string) __('No')) . '\'"></span>'
            . '</div>';
    }

    private function renderCheckboxInput(string $fieldId, string $json, string $label): string
    {
        return '<div class="flex items-center gap-3 pt-2" x-data="nebulaField_checkbox(' . $json . ')">'
            . '<input type="checkbox" id="' . $this->escaper->escapeHtmlAttr($fieldId) . '"'
            . ' x-model="value" :disabled="disabled" class="nebula-checkbox">'
            . '</div>';
    }

    private function renderDateInput(
        string $fieldId,
        string $json,
        string $validateAttr,
        string $validationClass = ''
    ): string {
        return '<div x-data="nebulaField_date(' . $json . ')">'
            . '<input type="date" id="' . $this->escaper->escapeHtmlAttr($fieldId) . '" x-model="value"'
            . ' :disabled="disabled"'
            . $validateAttr
            . ' class="' . $this->inputClass($validationClass) . '">'
            . '</div>';
    }

    private function renderNumberInput(
        string $fieldId,
        string $json,
        string $validateAttr,
        string $validationClass = ''
    ): string {
        return '<div x-data="nebulaField_number(' . $json . ')">'
            . '<input type="number" id="' . $this->escaper->escapeHtmlAttr($fieldId) . '"'
            . ' x-model="value" :step="step" :disabled="disabled"'
            . $validateAttr
            . ' class="' . $this->inputClass($validationClass) . '">'
            . '</div>';
    }

    private function renderColorInput(string $fieldId, string $json): string
    {
        return '<div x-data="nebulaField_color(' . $json . ')">'
            . '<input type="color" id="' . $this->escaper->escapeHtmlAttr($fieldId) . '"'
            . ' x-model="value" :disabled="disabled" class="h-10 w-16 cursor-pointer rounded-lg border-0 p-1 shadow-sm">'
            . '</div>';
    }

    private function renderHiddenModel(string $fieldName, string $value): string
    {
        $json = $this->jsonConfig(['fieldName' => $fieldName, 'value' => $value]);

        return '<div x-data="nebulaField_hidden(' . $json . ')" hidden></div>';
    }

    /**
     * A stored category image as core's category form hands it over: name and media URL.
     *
     * Posted back untouched, a bare filename would be read as a file inside the category dir and renamed
     * `_1` by the backend model, where a media URL is kept as is.
     *
     * @param mixed $stored Stored value, as the entity holds it
     * @return mixed The [name, url] shape for a stored filename, anything else unchanged
     */
    private function storedImageValue(?DataObject $entity, string $attrCode, mixed $stored): mixed
    {
        if (!$entity instanceof Category || !is_string($stored) || $stored === '') {
            return $stored;
        }

        return [[
            'name' => basename($stored),
            'url' => $this->categoryImage->getUrl($entity, $attrCode),
        ]];
    }

    /**
     * Image field — AJAX-uploaded the moment a file is chosen, then serialized with the
     * form as the imageUploader value shape `field[0][name|file|url|tmp_name]`. This is the
     * ONLY shape Magento's image-uploader backed attributes (e.g. the category `image`
     * attribute) accept on save; a plain multipart `<input type="file">` is silently dropped
     * by the backend model. Mirrors the SimpleForm field/image.phtml component.
     *
     * @param mixed $rawValue Stored value — usually [['url' => ..., 'name' => ...]] (the
     *                        backend model's afterLoad shape) or a scalar URL/filename.
     */
    private function renderImage(
        EavForm $block,
        string $fieldId,
        string $fieldName,
        mixed $rawValue,
        string $uploadRoute,
        string $label,
        bool $isRequired,
        string $noteHtml,
        string $scopeLabel = '',
        bool $isDisabled = false
    ): string {
        $currentUrl = '';
        $currentName = '';
        if (is_array($rawValue)) {
            $first = reset($rawValue);
            if (is_array($first)) {
                $currentUrl = (string) ($first['url'] ?? $first['name'] ?? '');
                $currentName = (string) ($first['name'] ?? '');
            } elseif ($first !== false) {
                $currentUrl = (string) $first;
            }
        } elseif ($rawValue !== null) {
            $currentUrl = (string) $rawValue;
        }

        $config = htmlspecialchars(
            (string) json_encode([
                'fieldName' => $fieldName,
                'value' => $currentUrl,
                'name' => $currentName,
                'uploadUrl' => $block->getUrl($uploadRoute),
                'disabled' => $isDisabled,
                'required' => $isRequired,
            ], JSON_UNESCAPED_SLASHES),
            ENT_QUOTES,
            'UTF-8'
        );

        $choose = $this->escaper->escapeJs((string) __('Choose Image'));
        $uploading = $this->escaper->escapeJs((string) __('Uploading…'));
        $required = $isRequired ? '<span class="nebula-req">*</span>' : '';

        // Pro fills these with the media page's focal picker; `currentAsset()` on the field is its contract.
        // A disabled field defers to whatever disabled it, which owns the focal point then.
        $focalOverlay = $isDisabled ? '' : trim((string) $block->getChildHtml('image_preview_overlay'));
        $focalControls = $isDisabled ? '' : trim((string) $block->getChildHtml('image_focal_controls'));

        $control = '<div x-data="nebulaField_image(' . $config . ')" class="space-y-2">'
            . '<template x-if="previewUrl">'
            . '<div class="relative w-fit">'
            . '<img :src="previewUrl" alt="" class="nebula-image-thumb">'
            . ($focalOverlay !== '' ? '<template x-if="currentAsset()">' . $focalOverlay . '</template>' : '')
            . '</div>'
            . '</template>'
            . ($focalControls !== '' ? '<template x-if="currentAsset()">' . $focalControls . '</template>' : '')
            . '<input type="file" x-ref="fileInput" accept="image/*" class="hidden" @change="handleUpload($event)">'
            . '<div class="flex flex-wrap items-center gap-3">'
            . '<button type="button" @click="$refs.fileInput.click()" :disabled="uploading || disabled"'
            . ' class="nebula-btn nebula-btn--soft">'
            . '<span x-text="uploading ? \'' . $uploading . '\' : \'' . $choose . '\'"></span>'
            . '</button>'
            . '<button type="button" x-show="uploaded && !uploading" @click="clearImage()"'
            . ' class="nebula-link-action nebula-link-action--danger">' . $this->escaper->escapeHtml((string) __('Cancel upload')) . '</button>'
            . '<span x-show="fileName" class="nebula-inline-control__label" x-text="fileName"></span>'
            . '</div>'
            . '<p x-show="error" x-text="error" class="nebula-text-error" x-cloak></p>'
            . '</div>';

        return '<div class="grid grid-cols-3 gap-4 py-4">'
            . '<label for="' . $this->escaper->escapeHtmlAttr($fieldId) . '" class="nebula-form-row__label">'
            . $this->escaper->escapeHtml($label) . ' ' . $required . $this->scopeLabelHtml($scopeLabel)
            . '</label>'
            . '<div class="col-span-2">' . $control . $noteHtml . '</div></div>';
    }

    private function renderMultiselect(
        EavForm $block,
        LayoutInterface $layout,
        \Magento\Eav\Model\Entity\Attribute\AbstractAttribute $attribute,
        string $attrCode,
        string $fieldName,
        mixed $fieldValue,
        string $label,
        string $noteHtml,
        bool $isRequired,
        string $scopeLabel = ''
    ): string {
        $selectedValues = is_array($fieldValue)
            ? $fieldValue
            : array_filter(explode(',', (string) ($fieldValue ?? '')));
        $selectedValues = array_map('strval', $selectedValues);
        $options = [];

        foreach ($block->getAttributeOptions($attribute) as $option) {
            $optVal = $option['value'];
            if ($optVal === '') {
                continue;
            }
            $options[] = ['value' => $optVal, 'label' => $option['label']];
        }

        return $this->multiselectRow(
            $layout,
            $fieldName,
            $options,
            $selectedValues,
            $label,
            $noteHtml,
            $isRequired,
            $scopeLabel
        );
    }

    /**
     * @param LayoutInterface $layout
     * @param string $fieldName
     * @param array<int, array{value: mixed, label: mixed}> $options
     * @param string[] $selectedValues
     * @param string $label
     * @param string $noteHtml
     * @param bool $isRequired
     * @param string $scopeLabel
     * @return string
     */
    private function multiselectRow(
        LayoutInterface $layout,
        string $fieldName,
        array $options,
        array $selectedValues,
        string $label,
        string $noteHtml,
        bool $isRequired,
        string $scopeLabel = ''
    ): string {
        /** @var Template $renderer */
        $renderer = $layout->createBlock(Template::class);
        $renderer->setData('module_name', 'Nebula_Component');
        $renderer->setTemplate('Nebula_Component::snippet/searchable_multiselect.phtml');
        // Note: searchable_multiselect uses the field name + "[]" convention internally.
        // We route through the snippet but still rely on the model layer's
        // multiselect serialization when the snippet is wrapped by Alpine.
        $renderer->setData('field_name', $fieldName . '[]');
        $renderer->setData('options', $options);
        $renderer->setData('selected', $selectedValues);
        $renderer->setData('placeholder', (string) __('Search %1...', $label));
        $renderer->setData('label', $label);
        $renderer->setData('required', $isRequired);

        $required = $isRequired ? '<span class="nebula-req">*</span>' : '';

        $labelId = 'nebula-multiselect-' . hash('crc32b', $fieldName) . '-label';

        return '<div class="grid grid-cols-3 gap-4 py-4" role="group" aria-labelledby="' . $labelId . '">'
            . '<span id="' . $labelId . '" class="nebula-form-row__label">'
            . $this->escaper->escapeHtml($label) . ' ' . $required . $this->scopeLabelHtml($scopeLabel)
            . '</span>'
            . '<div class="col-span-2">' . $renderer->toHtml() . $noteHtml . '</div></div>';
    }

    private function scopeLabelHtml(string $scopeLabel): string
    {
        return $scopeLabel === ''
            ? ''
            : ' <span class="nebula-form-row__scope">' . $this->escaper->escapeHtml($scopeLabel) . '</span>';
    }

    private function buildValidationConfig(string $fieldType, bool $isRequired, string $label): array
    {
        $rules = ['label' => $label];

        if ($isRequired) {
            $rules['required'] = true;
        }
        if ($fieldType === 'number') {
            $rules['number'] = true;
        }
        if ($fieldType === 'email') {
            $rules['email'] = true;
        }

        return $rules;
    }

    /**
     * The control's class list, carrying the attribute's declared validation
     * verbatim so the client-side translator can read it.
     */
    private function inputClass(string $validationClass): string
    {
        return $validationClass === ''
            ? self::INPUT_CLASS
            : self::INPUT_CLASS . ' ' . $this->escaper->escapeHtmlAttr($validationClass);
    }

    private function buildValidateAttr(array $validationConfig): string
    {
        $label = (string) ($validationConfig['label'] ?? 'Field');
        unset($validationConfig['label']);

        $rules = [];
        foreach ($validationConfig as $name => $value) {
            if ($value === true) {
                $rules[] = $name;
            } elseif (is_string($value) || is_int($value)) {
                // A bound travels with its rule: `maxLength:255`.
                $rules[] = $name . ':' . $value;
            }
        }

        if ($rules === []) {
            return '';
        }

        return ' data-validate="' . $this->escaper->escapeHtmlAttr(implode('|', $rules)) . '"'
            . ' data-validate-label="' . $this->escaper->escapeHtmlAttr($label) . '"';
    }

    private function encodeValue(string $fieldType, mixed $value): mixed
    {
        if ($fieldType === 'toggle' || $fieldType === 'checkbox') {
            return (bool) $value;
        }

        if ($fieldType === 'date' && $value) {
            try {
                return (new \DateTimeImmutable((string) $value))->format('Y-m-d');
            } catch (\Exception) {
                return '';
            }
        }

        return (string) ($value ?? '');
    }

    private function encodeOptions(array $options): array
    {
        $result = [];

        foreach ($options as $option) {
            $optVal = is_array($option) ? ($option['value'] ?? '') : $option;
            $optLabel = is_array($option) ? ($option['label'] ?? '') : $option;

            if (is_array($optVal)) {
                continue;
            }

            $result[] = ['value' => (string) $optVal, 'label' => (string) $optLabel];
        }

        return $result;
    }

    private function jsonConfig(array $data): string
    {
        // htmlspecialchars so the JSON can live inside x-data="..."
        return htmlspecialchars(
            (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}
