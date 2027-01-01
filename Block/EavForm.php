<?php

declare(strict_types=1);

namespace Nebula\Form\Block;

use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\DataObject;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Component\Api\V1\SnippetResolverInterface;
use Nebula\Component\Model\DataProviderResolver;
use Nebula\Form\Model\Eav\AttributeGroupLoader;
use Nebula\Form\Model\Eav\AttributeGroupRenderer;
use Nebula\Form\Model\Eav\LayoutAttributeCollector;
use Nebula\Form\Model\Field\CmsBlockOptionScope;
use Nebula\Form\Model\Field\EavFieldRenderer;
use Nebula\Form\Model\Field\EavFieldResolver;
use Nebula\Form\Model\Field\EavFieldTypeMapper;
use Nebula\Form\Model\FieldNamer;
use Nebula\Form\Model\Form\CustomButtonResolver;
use Nebula\Form\Model\Form\HiddenInputResolver;
use Nebula\Form\Model\Form\LayoutTreeRenderer;
use Nebula\Form\Model\Form\SectionRenderer;

/**
 * EAV form block. Delegates attribute loading, applicability, group rendering
 * and section markup to injected services — keeping the block as a thin
 * orchestrator over the form definition.
 */
class EavForm extends Template
{
    /** Set on an unsaved entity that carries the input of a refused save. */
    public const REFILLED = '_refused_input';

    /** @var array<string, mixed>|null */
    private ?array $definition = null;

    /** @var array<string, mixed>|null */
    private ?array $entityData = null;

    /** @var \Magento\Framework\DataObject|null */
    private ?DataObject $entity = null;

    private bool $entityLoaded = false;

    /** @var \Magento\Eav\Model\Entity\Attribute\AbstractAttribute[]|null */
    private ?array $hiddenFormAttributes = null;

    public function __construct(
        Context $context,
        private readonly DefinitionResolverInterface $definitionResolver,
        private readonly SnippetResolverInterface $snippetResolver,
        private readonly DataProviderResolver $dataProviderResolver,
        private readonly FormKey $formKey,
        private readonly FieldNamer $fieldNamer,
        private readonly EavFieldRenderer $fieldRenderer,
        private readonly LayoutTreeRenderer $layoutTreeRenderer,
        private readonly AttributeGroupLoader $attributeGroupLoader,
        private readonly AttributeGroupRenderer $attributeGroupRenderer,
        private readonly LayoutAttributeCollector $layoutAttributeCollector,
        private readonly EavFieldResolver $fieldResolver,
        private readonly EavFieldTypeMapper $fieldTypeMapper,
        private readonly HiddenInputResolver $hiddenInputResolver,
        private readonly SectionRenderer $sectionRenderer,
        private readonly CustomButtonResolver $customButtonResolver,
        private readonly CmsBlockOptionScope $cmsBlockOptionScope,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setTemplate('Nebula_Form::eav/form.phtml');
    }

    /**
     * Resolve a `snippet.<id>` renderer reference (as declared in the form
     * definition's `settings.sidebarRenderer` / `settings.drawerRenderer`)
     * to the snippet manifest entry. Returns null when the reference is
     * empty, malformed, or unknown — callers degrade to "no sidebar" rather
     * than crashing the form render.
     *
     * @return array<string, mixed>|null
     */
    public function resolveSnippet(string $rendererRef): ?array
    {
        if ($rendererRef === '' || !str_starts_with($rendererRef, 'snippet.')) {
            return null;
        }

        try {
            return $this->snippetResolver->resolve(substr($rendererRef, 8));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Render a sidebar/drawer snippet through the SectionRenderer so its
     * registered ViewModel (SnippetViewModelRegistry) is injected under
     * `view_model` — exactly the path form sections use. Rendering the snippet
     * with a bare Template block would skip that injection and break any
     * sidebar snippet that needs a ViewModel (e.g. category_navigation_tree).
     */
    public function renderSidebar(string $rendererRef): string
    {
        if ($rendererRef === '') {
            return '';
        }

        return $this->sectionRenderer->render(
            $this->getLayout(),
            ['renderer' => $rendererRef],
            [
                'entity' => $this->getEntity(),
                'entity_data' => $this->getEntityData(),
                'form_block' => $this,
            ]
        );
    }

    public function getFieldNamer(): FieldNamer
    {
        return $this->fieldNamer;
    }

    public function getFieldRenderer(): EavFieldRenderer
    {
        return $this->fieldRenderer;
    }

    public function getLayoutTreeRenderer(): LayoutTreeRenderer
    {
        return $this->layoutTreeRenderer;
    }

    public function getFieldPrefix(): ?string
    {
        $prefix = $this->getDefinition()['settings']['fieldPrefix'] ?? null;

        return $prefix === '' ? null : $prefix;
    }

    protected function _beforeToHtml(): self
    {
        if (!$this->getData('_sidebar_rendered')) {
            $def = $this->getDefinition();
            if (!empty($def['settings']['template'])) {
                $this->setTemplate($def['settings']['template']);
            }
        }

        return parent::_beforeToHtml();
    }

    public function getDefinition(): array
    {
        if ($this->definition === null) {
            $this->definition = $this->definitionResolver->resolve('form', $this->getFormId());
        }

        return $this->definition;
    }

    public function getFormId(): string
    {
        return (string) $this->getData('form_id');
    }

    /**
     * Extra toolbar buttons declared by the definition, beside the shell's own
     * Back / Delete / Save. See CustomButtonResolver for the shapes.
     *
     * form-shell.phtml asks for these with `method_exists`, so an EAV form that
     * did not answer rendered none of them and reported nothing — the same
     * shape as a button declared on a removed UI component.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomButtons(): array
    {
        return $this->customButtonResolver->resolve($this->getDefinition(), $this->getEntityId());
    }

    public function getEntityId(): ?string
    {
        $definition = $this->getDefinition();
        $idParam = $definition['dataSource']['config']['identifierParam']
            ?? $definition['settings']['identifierParam']
            ?? 'id';
        $entityId = $this->getRequest()->getParam($idParam);

        return $entityId !== null ? (string) $entityId : null;
    }

    public function getEntity(): ?DataObject
    {
        if (!$this->entityLoaded) {
            $this->loadEntityData();
        }

        return $this->entity;
    }

    public function getEntityData(): array
    {
        if ($this->entityData === null) {
            $this->loadEntityData();
        }

        return $this->entityData ?? [];
    }

    public function getEntityTypeCode(): string
    {
        return $this->getDefinition()['entity'] ?? '';
    }

    /**
     * @return \Magento\Eav\Model\Entity\Attribute\Group[]
     */
    public function getAttributeGroups(): array
    {
        $attributeSetId = isset($this->getEntityData()['attribute_set_id'])
            ? (int) $this->getEntityData()['attribute_set_id']
            : null;

        return $this->attributeGroupLoader->getAttributeGroups(
            $this->getEntityTypeCode(),
            $attributeSetId
        );
    }

    /**
     * @return \Magento\Eav\Model\Entity\Attribute\AbstractAttribute[]
     */
    public function getGroupAttributes(string $groupCode): array
    {
        $attributeSetId = isset($this->getEntityData()['attribute_set_id'])
            ? (int) $this->getEntityData()['attribute_set_id']
            : null;

        return $this->attributeGroupLoader->getGroupAttributes(
            $this->getEntityTypeCode(),
            $groupCode,
            $attributeSetId
        );
    }

    public function getAttribute(string $attributeCode): ?AbstractAttribute
    {
        return $this->attributeGroupLoader->getAttribute(
            $this->getEntityTypeCode(),
            $attributeCode
        );
    }

    public function getFieldType(AbstractAttribute $attribute): string
    {
        return $this->fieldTypeMapper->map(
            $attribute,
            $this->getFieldOverrides($attribute->getAttributeCode())
        );
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getAttributeOptions(AbstractAttribute $attribute): array
    {
        $options = $this->fieldTypeMapper->getOptions($attribute);
        if ($this->getEntityTypeCode() !== 'catalog_category') {
            return $options;
        }

        return $this->cmsBlockOptionScope->filter(
            $attribute,
            $options,
            $this->getEntity(),
            (int) $this->getRequest()->getParam('store', 0)
        );
    }

    public function getFieldValue(string $attributeCode): mixed
    {
        return $this->getEntityData()[$attributeCode] ?? null;
    }

    public function getFieldOverrides(string $attributeCode): array
    {
        $overrides = $this->fieldResolver->getFieldOverrides($this->getDefinition(), $attributeCode);

        return $this->isHiddenFormAttribute($attributeCode) ? ['disabled' => true] + $overrides : $overrides;
    }

    /**
     * @return \Magento\Eav\Model\Entity\Attribute\AbstractAttribute[]
     */
    public function getHiddenFormAttributes(): array
    {
        return $this->hiddenFormAttributes ??= $this->attributeGroupRenderer->getHiddenFormAttributes(
            $this->getEntityTypeCode(),
            $this->getDefinition(),
            $this->getEntityData(),
            $this->getExplicitFieldCodes(),
            $this->getExplicitGroupCodes()
        );
    }

    private function isHiddenFormAttribute(string $attributeCode): bool
    {
        foreach ($this->getHiddenFormAttributes() as $attribute) {
            if ($attribute->getAttributeCode() === $attributeCode) {
                return true;
            }
        }

        return false;
    }

    public function hasCustomRenderer(string $attributeCode): bool
    {
        return !empty($this->getFieldOverrides($attributeCode)['renderer']);
    }

    public function renderCustomField(string $attributeCode): string
    {
        $overrides = $this->getFieldOverrides($attributeCode);
        $renderer = (string) ($overrides['renderer'] ?? '');

        return $this->sectionRenderer->render(
            $this->getLayout(),
            ['renderer' => $renderer],
            [
                'attribute_code' => $attributeCode,
                'entity' => $this->getEntity(),
                'entity_data' => $this->getEntityData(),
                'config' => $overrides,
                'form_block' => $this,
            ]
        );
    }

    public function getSaveUrl(): string
    {
        $definition = $this->getDefinition();
        $saveUrl = (string) ($definition['settings']['saveUrl'] ?? '*/*/save');

        $params = $this->hiddenInputResolver->resolveSaveUrlParams(
            $definition,
            $this->getRequest(),
            $this->getEntityData()
        );

        return $this->getUrl($saveUrl, $params);
    }

    /**
     * @return array<string, string|string[]>
     */
    public function getHiddenInputs(): array
    {
        $inputs = $this->hiddenInputResolver->resolve(
            $this->getDefinition(),
            $this->getRequest(),
            $this->getEntityData()
        );

        return $this->withIdentifier($inputs);
    }

    /**
     * Put the record id in the POST body as well as the URL.
     *
     * The simple `Form` block has done this since the CMS conversions, with a
     * comment explaining why; `EavForm` never did, and the two blocks disagreeing
     * about something this basic is D12's rule for the third time. What the
     * omission cost, measured rather than reasoned about:
     *
     * - **Customer could not be saved at all.** Core reads the id from
     *   `customer[entity_id]` in the body, so every save was processed as a
     *   create and refused as a duplicate email (OPEN-WAVES D26).
     * - **Every category save re-parented the category.**
     *   `Category\Save::execute()` decides `$isNewCategory = !isset($post['entity_id'])`,
     *   and the new-category branch overwrites path and parent from
     *   `getParentCategory(null, null)` — tree root 1. Saving "What's New"
     *   unchanged moved its `parent_id` from 2 to 1. The path column is
     *   recomputed on save so the tree still rendered, which is why nobody saw
     *   it: the damage was a parent_id that no longer agreed with the path.
     *
     * Product is unaffected either way — `Catalog\Product\Save` reads the id
     * from the URL — but that is luck, not design, which is the whole point.
     *
     * @param array<string, string|string[]> $inputs
     * @return array<string, string|string[]>
     */
    private function withIdentifier(array $inputs): array
    {
        $entityId = $this->getEntityId();
        if ($entityId === null || $entityId === '') {
            return $inputs;
        }

        $definition = $this->getDefinition();
        $fieldName = (string) (
            $definition['settings']['identifierField']
            ?? $definition['dataSource']['config']['identifierParam']
            ?? $definition['settings']['identifierParam']
            ?? 'entity_id'
        );

        // A definition that already names the field wins — it knows something
        // this fallback does not.
        if ($fieldName !== '' && !isset($inputs[$fieldName])) {
            $inputs[$fieldName] = (string) $entityId;
        }

        return $inputs;
    }

    public function getBackUrl(): string
    {
        return $this->getUrl($this->getDefinition()['settings']['backUrl'] ?? '*/*/');
    }

    /**
     * Whether this record may be deleted. Mirrors
     * {@see \Nebula\Form\Block\Form::isDeletable()} — the two form
     * blocks are separate classes, and a capability implemented in one of them
     * is not a capability, it is a coincidence (see OPEN-WAVES D12).
     *
     * @return bool
     */
    public function isDeletable(): bool
    {
        return ($this->getEntityData()['_can_delete'] ?? true) !== false;
    }

    /**
     * Label for the primary submit button. Mirrors
     * {@see \Nebula\Form\Block\Form::getSaveLabel()}, for the same D12
     * reason as `isDeletable()` above.
     *
     * @return string
     */
    public function getSaveLabel(): string
    {
        $label = (string) ($this->getDefinition()['settings']['saveLabel'] ?? '');

        return $label !== '' ? $this->translate($label) : (string) __('Save');
    }

    /**
     * Whether to offer Save & Continue. Mirrors
     * {@see \Nebula\Form\Block\Form::showsSaveAndContinue()}.
     *
     * @return bool
     */
    public function showsSaveAndContinue(): bool
    {
        return ($this->getDefinition()['settings']['saveAndContinue'] ?? true) !== false;
    }

    /**
     * Provider-supplied notices about this record. Mirrors
     * {@see \Nebula\Form\Block\Form::getRecordNotices()} — both form
     * blocks include the same shell, so both must answer it.
     *
     * @return list<array{type: string, message: string}>
     */
    public function getRecordNotices(): array
    {
        $notices = $this->getEntityData()['_notices'] ?? [];
        if (!is_array($notices)) {
            return [];
        }

        $allowed = ['warning', 'error', 'success'];
        $out = [];

        foreach ($notices as $notice) {
            $message = is_array($notice) ? (string) ($notice['message'] ?? '') : (string) $notice;
            if ($message === '') {
                continue;
            }
            $type = is_array($notice) ? (string) ($notice['type'] ?? 'warning') : 'warning';
            $out[] = [
                'type' => in_array($type, $allowed, true) ? $type : 'warning',
                'message' => $message,
            ];
        }

        return $out;
    }

    public function getDeleteUrl(): string
    {
        $deleteUrl = (string) ($this->getDefinition()['settings']['deleteUrl'] ?? '');
        if ($deleteUrl === '' || !$this->isDeletable()) {
            return '';
        }

        $identifierParam = $this->getDeleteIdentifierParam();

        return $this->getUrl($deleteUrl, [$identifierParam => $this->getEntityId()]);
    }

    public function getDeleteIdentifierParam(): string
    {
        $definition = $this->getDefinition();

        return (string) (
            $definition['dataSource']['config']['identifierParam']
            ?? $definition['settings']['identifierParam']
            ?? 'id'
        );
    }

    public function getFormKey(): string
    {
        return $this->formKey->getFormKey();
    }

    public function translate(string $text): string
    {
        return (string) __($text);
    }

    public function getLayoutTree(): array
    {
        return $this->getDefinition()['layout'] ?? [];
    }

    public function isNewEntity(): bool
    {
        return $this->getEntityId() === null;
    }

    /**
     * Whether a field without a value may start with its default: a new record, unless its input came back from
     * a refused save. There an empty value is one the admin emptied.
     *
     * @param string $attrCode
     * @return bool
     */
    public function startsWithDefault(string $attrCode): bool
    {
        $entity = $this->getEntity();

        return $this->isNewEntity() && !($entity?->getData(self::REFILLED) && $entity->hasData($attrCode));
    }

    public function renderSection(array $section): string
    {
        if (!$this->sectionHasRenderer($section)) {
            return '';
        }

        return $this->sectionRenderer->render($this->getLayout(), $section, [
            'entity' => $this->getEntity(),
            'entity_data' => $this->getEntityData(),
            'form_block' => $this,
        ]);
    }

    /**
     * @param array<string, mixed> $section
     */
    private function sectionHasRenderer(array $section): bool
    {
        $renderers = $section['renderers'] ?? [];

        if (empty($renderers) && !empty($section['renderer'])) {
            $renderers = [(string) $section['renderer']];
        }

        foreach ($renderers as $renderer) {
            $renderer = (string) $renderer;

            if ($renderer !== '' && (str_starts_with($renderer, 'snippet.') || str_contains($renderer, '::'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    public function getExplicitFieldCodes(): array
    {
        return $this->layoutAttributeCollector->collectFieldCodes($this->getLayoutTree());
    }

    /**
     * @return array<int, string>
     */
    public function getExplicitGroupCodes(): array
    {
        return $this->layoutAttributeCollector->collectGroupCodes($this->getLayoutTree());
    }

    /**
     * @return array<string, array{label: string, attributes: \Magento\Eav\Model\Entity\Attribute\AbstractAttribute[]}>
     */
    public function getRemainingAttributeGroups(): array
    {
        return $this->attributeGroupRenderer->getRemainingGroups(
            $this->getEntityTypeCode(),
            $this->getDefinition(),
            $this->getEntityData(),
            array_merge(
                $this->getExplicitFieldCodes(),
                array_map(static fn ($attribute) => $attribute->getAttributeCode(), $this->getHiddenFormAttributes())
            ),
            $this->getExplicitGroupCodes()
        );
    }

    /**
     * Whether the layout itself places the remaining attribute groups (a tab/node flagged
     * "remainingGroups": true). When it does, the template must NOT also render them globally below
     * the tabs (that is what made them show under every tab).
     */
    public function layoutConsumesRemainingGroups(): bool
    {
        return $this->treeHasRemainingGroupsFlag($this->getLayoutTree());
    }

    /**
     * @param array<int, mixed> $nodes
     */
    private function treeHasRemainingGroupsFlag(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (!empty($node['remainingGroups'])) {
                return true;
            }
            if (
                !empty($node['children']) && is_array($node['children'])
                && $this->treeHasRemainingGroupsFlag($node['children'])
            ) {
                return true;
            }
        }

        return false;
    }

    public function isCompositeProduct(): bool
    {
        $typeCode = (string) ($this->getFieldValue('type_id') ?? 'simple');

        return $this->fieldResolver->isComposite($typeCode);
    }

    public function isQtyProduct(): bool
    {
        $typeCode = (string) ($this->getFieldValue('type_id') ?? 'simple');

        return $this->fieldResolver->tracksQty($typeCode);
    }

    public function isFieldApplicable(string $attributeCode): bool
    {
        $attribute = $this->getAttribute($attributeCode);

        if ($attribute === null) {
            return true;
        }

        if ($this->isHiddenFormAttribute($attributeCode)) {
            return $this->fieldResolver->appliesToType($attribute, $this->getEntityData());
        }

        $overrides = $this->getFieldOverrides($attributeCode);
        $explicitlyConfigured = !empty($overrides['type']) || !empty($overrides['renderer']);

        return $this->fieldResolver->isApplicable($attribute, $this->getEntityData(), $explicitlyConfigured);
    }

    /**
     * Whether the attribute's `apply_to` admits this product's type, regardless of which
     * snippet owns its rendering. A snippet slot names its attribute to ask this.
     *
     * @param string $attributeCode
     * @return bool
     */
    public function attributeAppliesToType(string $attributeCode): bool
    {
        $attribute = $this->getAttribute($attributeCode);

        return $attribute === null || $this->fieldResolver->appliesToType($attribute, $this->getEntityData());
    }

    public function setModuleOnBlock(Template $block, string $template): void
    {
        if (str_contains($template, '::')) {
            $block->setData('module_name', explode('::', $template, 2)[0]);
        }
    }

    private function loadEntityData(): void
    {
        $this->entityLoaded = true;
        $entityId = $this->getEntityId();
        $definition = $this->getDefinition();
        $providerAlias = (string) ($definition['dataSource']['provider'] ?? '');

        if ($entityId === null) {
            // For new entities, merge JSON defaults with any provider-supplied
            // defaults (e.g. request-param driven type_id / attribute_set_id).
            $providerDefaults = [];
            if ($providerAlias !== '') {
                $providerDefaults = $this->dataProviderResolver->fetch(
                    $providerAlias,
                    $definition['dataSource']['config'] ?? [],
                    ['entityId' => null]
                );
            }
            $this->entityData = array_merge($this->getDefaults(), $providerDefaults);
            $this->assignEntityFromData();
            return;
        }

        if ($providerAlias === '') {
            $this->entityData = [];
            return;
        }

        $this->entityData = $this->dataProviderResolver->fetch(
            $providerAlias,
            $definition['dataSource']['config'] ?? [],
            ['entityId' => $entityId]
        );

        $this->assignEntityFromData();
    }

    /**
     * Adopt the entity a provider handed back alongside its data.
     *
     * Both the new and the existing path go through this. A provider that can
     * describe an entity it has not saved yet is describing something a snippet
     * can render, and snippets that guard on `getEntity()` used to render
     * nothing at all on a create form because this only ran for saved records.
     */
    private function assignEntityFromData(): void
    {
        if (isset($this->entityData['_entity']) && $this->entityData['_entity'] instanceof DataObject) {
            $this->entity = $this->entityData['_entity'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getDefaults(): array
    {
        return $this->getDefinition()['defaults'] ?? [];
    }
}
