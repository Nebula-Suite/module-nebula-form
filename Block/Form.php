<?php

declare(strict_types=1);

namespace Nebula\Form\Block;

use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Component\Model\Authorization\DefinitionAccessControl;
use Nebula\Component\Model\DataProviderResolver;
use Nebula\Component\Model\OptionSourceResolver;
use Nebula\Form\Model\Definition\FormDefinitionNormalizer;
use Nebula\Form\Model\FieldNamer;
use Nebula\Form\Model\Form\FieldsetLayoutBuilder;
use Nebula\Form\Model\Form\HiddenInputResolver;
use Nebula\Form\Model\Form\LayoutNodeFlattener;
use Nebula\Form\Model\Form\SectionRenderer;
use Nebula\Form\Model\Field\WysiwygRendererInterface;

/**
 * SimpleForm block — flat DB-table-backed forms (CMS pages/blocks, customer
 * groups, catalog rules, tax rules, admin users, email templates, etc.).
 *
 * The block is a thin orchestrator: it pulls the definition, delegates to
 * services for layout flattening, section rendering and option resolution,
 * and exposes URLs + field metadata to the template.
 */
class Form extends Template
{
    /** @var array<string, mixed>|null */
    private ?array $definition = null;

    /** @var array<string, true> field types already logged, so a 30-field form warns once per type */
    private array $witnessedFieldTypes = [];

    /** @var array<string, mixed>|null */
    private ?array $entityData = null;

    /**
     * @param \Magento\Framework\View\Element\Template\Context $context
     * @param \Nebula\Component\Api\V1\DefinitionResolverInterface $definitionResolver
     * @param \Nebula\Component\Model\DataProviderResolver $dataProviderResolver
     * @param \Nebula\Component\Model\OptionSourceResolver $optionSourceResolver
     * @param \Magento\Framework\Data\Form\FormKey $formKey
     * @param \Nebula\Form\Model\FieldNamer $fieldNamer
     * @param \Nebula\Form\Model\Form\FieldsetLayoutBuilder $fieldsetLayoutBuilder
     * @param \Nebula\Form\Model\Form\LayoutNodeFlattener $layoutNodeFlattener
     * @param \Nebula\Form\Model\Form\SectionRenderer $sectionRenderer
     * @param \Nebula\Form\Model\Definition\FormDefinitionNormalizer $formDefinitionNormalizer
     * @param \Nebula\Component\Model\Authorization\DefinitionAccessControl $definitionAccessControl
     * @param \Nebula\Form\Model\Form\HiddenInputResolver $hiddenInputResolver
     * @param \Nebula\Form\Model\Field\WysiwygRendererInterface $wysiwygRenderer
     * @param \Nebula\Form\Model\Form\CustomButtonResolver $customButtonResolver
     * @param \Nebula\Component\Model\RendererPool $rendererPool The field-type registry.
     * @param array<string, string> $fieldTemplates DEPRECATED second registry, kept working because
     *        it is a public constructor argument. Register field types on
     *        `RendererPool::$fieldRenderers` instead — a `Model\Registry\FieldType` virtualType
     *        needs no PHP class, and the engine's registry is visible outside forms too.
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly DefinitionResolverInterface $definitionResolver,
        private readonly DataProviderResolver $dataProviderResolver,
        private readonly OptionSourceResolver $optionSourceResolver,
        private readonly FormKey $formKey,
        private readonly FieldNamer $fieldNamer,
        private readonly FieldsetLayoutBuilder $fieldsetLayoutBuilder,
        private readonly LayoutNodeFlattener $layoutNodeFlattener,
        private readonly SectionRenderer $sectionRenderer,
        private readonly FormDefinitionNormalizer $formDefinitionNormalizer,
        private readonly DefinitionAccessControl $definitionAccessControl,
        private readonly HiddenInputResolver $hiddenInputResolver,
        private readonly WysiwygRendererInterface $wysiwygRenderer,
        private readonly \Magento\Framework\Locale\ResolverInterface $localeResolver,
        private readonly \Nebula\Form\Model\Form\PagerResolver $pagerResolver,
        private readonly \Nebula\Form\Model\Form\CustomButtonResolver $customButtonResolver,
        private readonly \Nebula\Component\Model\RendererPool $rendererPool,
        private readonly \Nebula\Form\Model\Form\StoreScopeAvailability $storeScopeAvailability,
        private readonly array $fieldTemplates = [],
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setTemplate('Nebula_Form::form.phtml');
    }

    /**
     * Admin UI locale as a BCP 47 tag (e.g. "en-US"), for client-side Intl
     * formatting (the datetime field formats to this locale so the stock date
     * parsers accept the posted value).
     */
    public function getAdminLocale(): string
    {
        return str_replace('_', '-', (string) $this->localeResolver->getLocale());
    }

    /**
     * Resolve an externally-contributed field template id for a field type, or
     * '' when none is registered (the caller then falls back to the built-in
     * partial). Lets other modules supply a template for a type NebulaForm does
     * not ship itself, registered through NebulaComponent's `fieldRenderers` map,
     * without NebulaForm depending on them. No module in the tree registers one
     * today, so this returns '' on every type the built-in partials cover.
     *
     * @param string $type
     * @return string Template id like "Vendor_Module::field/markdown.phtml".
     */
    public function getFieldTemplateOverride(string $type): string
    {
        $registered = $this->rendererPool->getFieldTemplate($type);

        // The engine's registry wins. `fieldTemplates` is the older of the two mechanisms and is
        // kept working because it is a public constructor argument, but a field type registered
        // both ways should resolve the same in a form and everywhere else, and only the engine's
        // registry is visible to everywhere else.
        return $registered !== '' ? $registered : ($this->fieldTemplates[$type] ?? '');
    }

    /**
     * The outside witness for the text-input fallback (#349). The fallback
     * itself stays: a type from a legitimately disabled module must degrade,
     * not kill the page. What must not survive is the silence around it.
     *
     * @param string $type
     * @param string $fieldKey
     * @return void
     */
    public function witnessUnknownFieldType(string $type, string $fieldKey): void
    {
        if (isset($this->witnessedFieldTypes[$type])) {
            return;
        }
        $this->witnessedFieldTypes[$type] = true;
        $this->_logger->warning(sprintf(
            "Form '%s' field '%s' declares unregistered field type '%s'; rendering it as a text input. Use a built-in type or register one through NebulaComponent's fieldRenderers.",
            $this->getFormId(),
            $fieldKey,
            $type
        ));
    }

    /**
     * Return the resolved, normalized form definition (lazily loaded).
     *
     * @return array<string, mixed>
     */
    public function getDefinition(): array
    {
        if ($this->definition === null) {
            // NebulaUiBridge schedules this block with an inline_definition
            // argument. When present, skip the resolver and use it directly
            // (same pattern as NebulaGrid\Block\Grid).
            $inline = $this->getData('inline_definition');
            if (is_array($inline) && !empty($inline)) {
                $this->definition = $this->formDefinitionNormalizer->normalize($inline);
            } else {
                $raw = $this->definitionResolver->resolve('form', $this->getFormId());
                $this->definition = $this->formDefinitionNormalizer->normalize($raw);
            }
        }

        return $this->definition;
    }

    /**
     * Form identifier supplied via the block's `form_id` argument.
     *
     * @return string
     */
    public function getFormId(): string
    {
        return (string) $this->getData('form_id');
    }

    /**
     * Whether the current admin is authorized for this form's ACL resource.
     *
     * @return string
     */
    public function toHtml(): string
    {
        // Authorize before Magento can return a cached block fragment.
        return $this->isAllowed() ? parent::toHtml() : '';
    }

    public function isAllowed(): bool
    {
        return $this->definitionAccessControl->isAllowed($this->getDefinition());
    }

    /**
     * Resolve the edited entity id from the request, or null when creating.
     *
     * @return string|null
     */
    public function getEntityId(): ?string
    {
        $definition = $this->getDefinition();
        $idField = $definition['dataSource']['config']['identifierParam'] ?? 'id';
        $entityId = $this->getRequest()->getParam($idField);

        return $entityId !== null ? (string) $entityId : null;
    }

    /**
     * Whether the form is rendering a new (unsaved) entity.
     *
     * @return bool
     */
    public function isNewEntity(): bool
    {
        // Some forms edit a record that always exists and has no id to pass
        // around, because the subject is implied: Account Setting is whoever is
        // signed in. Without this they look new forever, so the shell titles
        // them "New …" and hides Delete on a record that was never creatable.
        if (!empty($this->getDefinition()['settings']['singleton'])) {
            return false;
        }

        return $this->getEntityId() === null;
    }

    /**
     * Whether this form is a view rather than an editor (`settings.readOnly`).
     *
     * The shell drops Save, Save & Continue, Delete and the pager's save
     * variants; Back and the record navigation stay. For the pages whose core
     * counterpart is a detail screen with no save at all — a physical theme is
     * not editable, a transaction and a billing agreement are records of
     * something that already happened.
     *
     * Fields still need their own `readonly`: this governs the chrome, not the
     * inputs, so a form can be read-only in the toolbar and still carry a
     * control that posts somewhere else.
     *
     * @return bool
     */
    public function isReadOnly(): bool
    {
        return !empty($this->getDefinition()['settings']['readOnly']);
    }

    /**
     * Label for the primary submit button (`settings.saveLabel`).
     *
     * Not every form's submit is a save. The Data Transfer pages are the clear
     * case — a button that runs an import should say so, and core's says
     * "Import Tax Rates" — but it applies to any page whose action has a name
     * of its own.
     *
     * @return string
     */
    public function getSaveLabel(): string
    {
        $label = (string) ($this->getDefinition()['settings']['saveLabel'] ?? '');

        return $label !== '' ? $this->translate($label) : (string) __('Save');
    }

    /**
     * Whether to offer Save & Continue (`settings.saveAndContinue`, default true).
     *
     * A form that performs an action rather than editing a record has nothing
     * to continue to: importing tax rates twice because the button implied a
     * draft would be a real mistake, not a cosmetic one.
     *
     * @return bool
     */
    public function showsSaveAndContinue(): bool
    {
        return ($this->getDefinition()['settings']['saveAndContinue'] ?? true) !== false;
    }

    /**
     * Whether the shell draws its own action bar (`settings.chrome`, default true).
     *
     * A form mounted inside a panel that already has a title, Back, Reset and
     * Save would otherwise render a second set of them. The four
     * `nebulaRecordManager` panels solve this by stripping
     * `.nebula-form-actions-bar` out of the HTML they fetch; a form the server
     * renders inline has no fetch to intercept, so it has to not emit the bar.
     *
     * Chrome only. The form still posts to the same place and still knows its
     * own save and delete URLs — the panel's buttons drive it.
     *
     * @return bool
     */
    public function showsChrome(): bool
    {
        return ($this->getDefinition()['settings']['chrome'] ?? true) !== false;
    }

    /**
     * Expose the field namer so templates can build submit names / DOM ids.
     *
     * @return \Nebula\Form\Model\FieldNamer
     */
    public function getFieldNamer(): FieldNamer
    {
        return $this->fieldNamer;
    }

    /**
     * Submit-time field-name prefix declared by the form settings (null if none).
     *
     * @return string|null
     */
    public function getFieldPrefix(): ?string
    {
        $prefix = $this->getDefinition()['settings']['fieldPrefix'] ?? null;

        return $prefix === '' ? null : $prefix;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    /**
     * Return the form's fieldsets, ordered for rendering.
     *
     * @return array<string, mixed>
     */
    public function getFieldsets(): array
    {
        $fieldsets = $this->getDefinition()['fieldsets'] ?? [];

        // Carry the assoc key forward as `name` so downstream consumers can
        // identify each fieldset after FieldsetLayoutBuilder::buildFromFieldsets
        // calls array_values() and drops the keys.
        foreach ($fieldsets as $key => &$fieldset) {
            if (!isset($fieldset['name'])) {
                $fieldset['name'] = (string) $key;
            }
        }
        unset($fieldset);

        uasort($fieldsets, static function (array $a, array $b): int {
            return ($a['position'] ?? 0) <=> ($b['position'] ?? 0);
        });

        return $fieldsets;
    }

    /**
     * Return the form's layout-tree nodes (empty for fieldset-based forms).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLayoutTree(): array
    {
        $layout = $this->getDefinition()['layout'] ?? [];

        return is_array($layout) ? array_values($layout) : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    /**
     * Return the flattened, renderable layout nodes for the form body.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRenderableNodes(): array
    {
        $layout = $this->getLayoutTree();

        if ($layout !== []) {
            return $this->layoutNodeFlattener->flatten($layout, $this->getAllFields());
        }

        return $this->fieldsetLayoutBuilder->buildFromFieldsets(
            $this->getFieldsets(),
            (string) ($this->getDefinition()['settings']['layout'] ?? 'single')
        );
    }

    /**
     * Return a fieldset's fields ordered by their `position`.
     *
     * @param array<string, mixed> $fieldset
     * @return array<string, array<string, mixed>>
     */
    public function getSortedFields(array $fieldset): array
    {
        $fields = $fieldset['fields'] ?? [];

        uasort($fields, static function (array $a, array $b): int {
            return ($a['position'] ?? 0) <=> ($b['position'] ?? 0);
        });

        return array_filter($fields, static fn (array $field): bool => ($field['visible'] ?? true) !== false);
    }

    /**
     * Return the entity data the form is populated from (lazily resolved).
     *
     * @return array<string, mixed>
     */
    /**
     * Return the entity data the form is populated from (lazily resolved).
     *
     * @return array<string, mixed>
     */
    public function getEntityData(): array
    {
        if (!$this->isAllowed()) {
            return [];
        }

        if ($this->entityData !== null) {
            return $this->entityData;
        }

        $entityId = $this->getEntityId();
        $definition = $this->getDefinition();
        $providerAlias = (string) ($definition['dataSource']['provider'] ?? '');

        // Gate on "is this a new record" rather than on "is there an id".
        // Identical for every form that has one, and it is what a singleton
        // needs: Account Setting has a record to load and no id to load it by.
        //
        // A new record still asks the provider, with a null id, and merges what
        // comes back over the definition's field defaults. This block used to
        // return the defaults alone and never call the provider at all, while
        // EavForm has always done it this way — a divergence, not a design, and
        // three providers were already written against the EAV behaviour and
        // silently doing nothing on a simple form: AdminUserProvider's
        // `is_active => 1` for a new admin, IntegrationProvider's restore of a
        // rejected post, and SourceProvider's. Providers that have nothing to
        // say for a new record return [] and are unaffected.
        if ($this->isNewEntity()) {
            $providerDefaults = $providerAlias === '' ? [] : $this->dataProviderResolver->fetch(
                $providerAlias,
                $definition['dataSource']['config'] ?? [],
                ['entityId' => null]
            );

            return $this->entityData = array_merge($this->getDefaults(), $providerDefaults);
        }

        if ($providerAlias === '') {
            return $this->entityData = [];
        }

        return $this->entityData = $this->dataProviderResolver->fetch(
            $providerAlias,
            $definition['dataSource']['config'] ?? [],
            ['entityId' => $entityId]
        );
    }

    /**
     * Resolve a single field's current value from the entity data.
     *
     * @param string $fieldKey
     * @return mixed
     */
    public function getFieldValue(string $fieldKey): mixed
    {
        $data = $this->getEntityData();
        foreach ($this->getFieldsets() as $fieldset) {
            if (isset($fieldset['fields'][$fieldKey]['valuePath'])) {
                $fieldKey = (string) $fieldset['fields'][$fieldKey]['valuePath'];
                break;
            }
        }

        // Fast path: flat key exists in data (e.g. "name" => "value")
        if (array_key_exists($fieldKey, $data)) {
            return $data[$fieldKey];
        }

        // Bracket path: "store[store_id]" must walk $data['store']['store_id'].
        // Providers commonly return nested arrays matching the HTML form
        // prefix (e.g. Store/Customer/Group providers returning
        // ['store' => [...]]) while the form JSON declares flat bracketed
        // names. Traverse the path so both shapes resolve.
        if (str_contains($fieldKey, '[')) {
            $path = preg_split('/[\[\]]+/', rtrim($fieldKey, ']'));
            if ($path === false || $path === []) {
                return null;
            }
            $value = $data;
            foreach ($path as $segment) {
                if ($segment === '') {
                    continue;
                }
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    return null;
                }
                $value = $value[$segment];
            }
            return $value;
        }

        return null;
    }

    /**
     * The default-scope config value a field's `resetToConfig` button puts back.
     *
     * @param string $path
     * @return string
     */
    public function getConfigDefault(string $path): string
    {
        return (string) $this->_scopeConfig->getValue($path);
    }

    /**
     * Admin route the form POSTs to on save.
     *
     * @return string
     */
    /**
     * Admin route the form POSTs to on save (with the identifier param injected).
     *
     * @return string
     */
    public function getSaveUrl(): string
    {
        $definition = $this->getDefinition();
        $saveUrl = (string) ($definition['settings']['saveUrl'] ?? '*/*/save');

        // Inject the entity's identifierParam (id / block_id / page_id / …)
        // into the save URL. Without it Magento's native save controllers
        // (cms/block/save, customer/group/save, …) treat every POST as a
        // CREATE and silently spawn duplicate records on edit. Same fix the
        // EAV form path already applies — keep both in sync.
        $params = $this->hiddenInputResolver->resolveSaveUrlParams(
            $definition,
            $this->getRequest(),
            $this->getEntityData()
        );

        return $this->getUrl($saveUrl, $params);
    }

    /**
     * Admin route the Back button navigates to.
     *
     * @return string
     */
    public function getBackUrl(): string
    {
        $settings = $this->getDefinition()['settings'] ?? [];

        // `backUrlParams` maps a URL param to an entity-data key, for records
        // whose Back is not a listing but the parent they belong to. An order
        // address belongs to an order, and core's own container sends Back to
        // `sales/order/view` with the order id rather than to the order grid.
        $params = [];
        foreach (($settings['backUrlParams'] ?? []) as $param => $field) {
            $value = $this->getEntityData()[$field] ?? null;
            if ($value !== null && $value !== '') {
                $params[(string) $param] = (string) $value;
            }
        }

        return $this->getUrl($settings['backUrl'] ?? '*/*/', $params);
    }

    /**
     * Optional record pager (prev/next navigation) for this form, or null when
     * the definition declares none. Generic; driven by `settings.pager`.
     *
     * @return array{prev: ?array{id: string, url: string}, next: ?array{id: string, url: string}}|null
     */
    public function getPager(): ?array
    {
        return $this->pagerResolver->resolve($this->getDefinition(), $this->getEntityId());
    }

    /**
     * Store views a store scope field shows as taken, as store view id => reason.
     *
     * @param string $fieldKey Field key within this form
     * @return array<string, string>
     */
    public function getTakenStoreViews(string $fieldKey): array
    {
        return $this->storeScopeAvailability->getTaken($this->getFormId(), $fieldKey, $this->getEntityId());
    }

    /**
     * Declared context params (e.g. ret / productId / customerId) read from the
     * request, rendered as hidden inputs so they survive save + prev/next nav.
     *
     * @return array<string, string>
     */
    public function getContextParams(): array
    {
        return $this->pagerResolver->contextParams($this->getDefinition());
    }

    /**
     * Whether *this* record may be deleted, as opposed to whether the form has
     * a delete route at all.
     *
     * `settings.deleteUrl` is a property of the form; deletability is often a
     * property of the record, and only the model knows it. Core expresses that
     * with a button provider — `InventorySalesAdminUi`'s stock DeleteButton
     * returns an empty array for the default stock and for any stock that still
     * has a sales channel — and a definition has no way to say the same thing.
     *
     * So the provider does. Returning `_can_delete => false` in the entity data
     * drops the button; the underscore marks it as engine-reserved rather than
     * a field, the same convention `_entity` already uses on EAV forms. Absent
     * means deletable, so no existing provider changes behaviour.
     *
     * This is chrome only. It is not a security boundary and must not be used
     * as one: the controller behind the button is what actually decides, and
     * core's guards stay where they are. Hiding a button an admin cannot use is
     * a courtesy, not a lock.
     *
     * @return bool
     */
    public function isDeletable(): bool
    {
        return ($this->getEntityData()['_can_delete'] ?? true) !== false;
    }

    /**
     * Provider-supplied notices about *this* record, rendered above the form.
     *
     * The sibling of `_can_delete`, and reserved the same way. For state the
     * page cannot otherwise explain: an inventory source carrying carrier links
     * is refused by a core validator on every save, with a message about a
     * Global Shipping setting that appears in no admin screen — without a word
     * here the admin has a form that cannot be saved and no way to find out
     * why. Not for validation, which belongs on the field it concerns.
     *
     * Shape: `_notices => [['type' => 'warning', 'message' => '…'], …]`. Type
     * falls back to `warning` and is clamped to the alert modifiers that exist,
     * so a provider cannot inject a class name.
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

    /**
     * Admin route the Delete button posts to (empty when delete is disabled).
     *
     * Empty covers both "this form declares no delete route" and "this record
     * says it cannot be deleted", because every shell treats them the same:
     * no button. {@see isDeletable()} tells them apart for anything that needs
     * to.
     *
     * @return string
     */
    public function getDeleteUrl(): string
    {
        $deleteUrl = (string) ($this->getDefinition()['settings']['deleteUrl'] ?? '');
        if ($deleteUrl === '' || !$this->isDeletable()) {
            return '';
        }

        // Use the JSON-declared identifierParam (e.g. page_id, customer_id) so
        // the vendor delete controller's `getParam(<name>)` can read it.
        // Defaults to 'id' for backwards compatibility. `settings.deleteParam`
        // overrides it for the controllers that read the id under a different
        // name than the edit route does: core's deleteStore wants `item_id`
        // where the edit route uses `store_id`.
        $identifierParam = (string) (
            $this->getDefinition()['settings']['deleteParam']
            ?? $this->getDefinition()['dataSource']['config']['identifierParam']
            ?? 'id'
        );

        return $this->getUrl($deleteUrl, [$identifierParam => $this->getEntityId()]);
    }

    /**
     * Heading of the Delete confirmation, naming the record when the definition says which field
     * holds its name (`settings.deleteNameField`) and that field has a value.
     *
     * @return string
     */
    public function getDeleteConfirmTitle(): string
    {
        $nameField = (string) ($this->getDefinition()['settings']['deleteNameField'] ?? '');
        $name = $nameField === '' ? '' : trim((string) ($this->getEntityData()[$nameField] ?? ''));

        return $name === ''
            ? (string) __('Delete this item?')
            : (string) __('Delete "%1"?', $name);
    }

    /**
     * Request param name carrying the identifier for the delete action.
     *
     * @return string
     */
    public function getDeleteIdentifierParam(): string
    {
        return (string) (
            $this->getDefinition()['settings']['deleteParam']
            ?? $this->getDefinition()['dataSource']['config']['identifierParam']
            ?? 'id'
        );
    }

    /**
     * Extra toolbar buttons declared by the definition, beside the shell's own
     * Back / Delete / Save. See CustomButtonResolver for the shapes.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomButtons(): array
    {
        return $this->customButtonResolver->resolve($this->getDefinition(), $this->getEntityId());
    }

    /**
     * Current admin form key for CSRF-protected form submission.
     *
     * @return string
     */
    /**
     * Current admin form key for CSRF-protected form submission.
     *
     * @return string
     */
    public function getFormKey(): string
    {
        return $this->formKey->getFormKey();
    }

    /**
     * Translate a string through Magento's i18n layer.
     *
     * @param string $text
     * @return string
     */
    public function translate(string $text): string
    {
        return (string) __($text);
    }

    /**
     * Resolve field options, in precedence order: options the provider
     * supplied for *this record*, then the definition's inline `options`, then
     * a registered `optionsSource` alias.
     *
     * Why a provider gets a say. An option list is usually a property of the
     * form and belongs in the definition. Sometimes it is a property of the
     * record and only the provider knows it: core scopes a website's Default
     * Store to the groups of that website, and a store's Default Store View to
     * the views of that store. A global alias cannot express either, and
     * offering the full ladder is not a cosmetic difference — picking a group
     * belonging to another website writes a store tree that contradicts
     * itself.
     *
     * So the provider may return `_options => ['<field key>' => [rows…]]` in
     * the entity data. Reserved with a leading underscore, the same convention
     * as `_can_delete` and `_notices`; a field key that is absent falls
     * straight through to the definition, so no existing provider changes
     * behaviour. Rows use the same shape a source yields — `value`, `label`,
     * and optionally `depth` / `group` for a ladder.
     *
     * Declaring an `optionsSource` as well is worth doing: on a new record the
     * provider has no record to scope to and returns nothing, and the alias is
     * what the create page falls back to.
     *
     * @param array<string, mixed> $field
     * @param string $fieldKey The definition's key for this field, e.g.
     *        `website[default_group_id]`. Empty when a caller has no key to
     *        offer, which simply skips the provider lookup.
     * @return array<int, array{value: string|null, label: string, depth?: int, group?: bool}|string>
     */
    public function getFieldOptions(array $field, string $fieldKey = ''): array
    {
        if ($fieldKey !== '') {
            $provided = $this->getEntityData()['_options'][$fieldKey] ?? null;
            if (is_array($provided)) {
                return $provided;
            }
        }

        if (!empty($field['options']) && is_array($field['options'])) {
            return $field['options'];
        }

        if (!empty($field['optionsSource'])) {
            return $this->optionSourceResolver->toOptionArray(
                (string) $field['optionsSource'],
                (string) ($field['optionsMethod'] ?? 'toOptionArray')
            );
        }

        return [];
    }

    /**
     * Build the hidden inputs (declared hiddenFields + entity identifier).
     *
     * @return array<string, string|string[]>
     */
    public function getHiddenRouteFields(): array
    {
        $hidden = $this->getDefinition()['hiddenFields'] ?? [];
        $result = [];

        foreach ($hidden as $name => $value) {
            $result[(string) $name] = (string) $value;
        }

        // `settings.hiddenInputs` — a value the save controller needs that the
        // record does not carry as a field, taken from the request or the
        // entity data. `EavForm` has honoured this since it was written and
        // this block never did, which made it an extension point in one half
        // of a pair, i.e. a coincidence (D12's rule, again).
        //
        // What the omission cost: newsletter queue creation could not work at
        // all. Core's Queue\Save reads `template_id` from the request to know
        // which template is being queued, and the value only ever exists on
        // the GET — so the POST arrived without it and the INSERT died on a
        // foreign key, with the queue row never created. It is a flat form, so
        // the one mechanism that could have carried the value was the one this
        // block did not implement.
        //
        // Declared inputs lose to `hiddenFields` on a name collision: a static
        // value written in the definition is a more explicit statement of
        // intent than a source expression.
        $declared = $this->hiddenInputResolver->resolve(
            $this->getDefinition(),
            $this->getRequest(),
            $this->getEntityData()
        );

        foreach ($declared as $name => $value) {
            if (!isset($result[$name])) {
                $result[(string) $name] = $value;
            }
        }

        // Native Magento save controllers (Cms\Page\Save, Cms\Block\Save,
        // CatalogRule\Promo\Catalog\Save, …) read the entity id via
        // getParam(), then call $model->setData(getPostValue()). If the
        // identifier isn't in the POST body, setData() clobbers it back to
        // null and the repository INSERTs a new row. Inject the identifier
        // as a hidden POST input on every edit so the body carries it too.
        //
        // Two distinct names exist in the JSON:
        //   - settings.identifierField  → the POST-body field the controller
        //                                 reads (e.g. role_id, page_id,
        //                                 "user[user_id]"). Required for the
        //                                 hidden input here.
        //   - dataSource.config.identifierParam → the URL query param (e.g.
        //                                 rid for /editrole/rid/N). Used for
        //                                 the save/delete URL construction.
        // Prefer identifierField; fall back to identifierParam when a form
        // doesn't distinguish them (most forms share the same name for both).
        $entityId = $this->getEntityId();
        if ($entityId !== null && $entityId !== '') {
            $definition  = $this->getDefinition();
            $fieldName = (string) (
                $definition['settings']['identifierField']
                ?? $definition['dataSource']['config']['identifierParam']
                ?? $definition['settings']['identifierParam']
                ?? 'id'
            );
            if (!isset($result[$fieldName])) {
                $result[$fieldName] = (string) $entityId;
            }
        }

        return $result;
    }

    /**
     * Render a layout section/snippet body, or '' when it has no renderer.
     *
     * @param array<string, mixed> $section
     * @return string
     */
    public function renderSection(array $section): string
    {
        if (!$this->hasRenderableSection($section)) {
            return '';
        }

        return $this->sectionRenderer->render($this->getLayout(), $section, [
            'entity_data' => $this->getEntityData(),
            'form_block' => $this,
        ]);
    }

    /**
     * Render the WYSIWYG control markup for a wysiwyg field.
     *
     * @param string $fieldKey
     * @param array<string, mixed> $field
     * @param string $fieldName
     * @param string $fieldId
     * @param mixed $fieldValue
     * @param bool $isRequired
     * @param bool $isDisabled
     * @return string
     */
    public function renderWysiwygFieldControl(
        string $fieldKey,
        array $field,
        string $fieldName,
        string $fieldId,
        mixed $fieldValue,
        bool $isRequired,
        bool $isDisabled
    ): string {
        $validation = $field['validation'] ?? [];

        if (!is_array($validation)) {
            $validation = [];
        }

        $validation['label'] = $this->translate((string) ($field['label'] ?? $fieldKey));

        $config = $this->escapeHtmlAttr(
            (string) json_encode([
                'fieldName' => $fieldName,
                'value' => (string) ($fieldValue ?? ''),
                'disabled' => $isDisabled,
                'required' => $isRequired,
                'rows' => (int) ($field['rows'] ?? 5),
                'validation' => $validation,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        $rules = [];
        if ($isRequired) {
            $rules[] = 'required';
        }

        foreach ($validation as $rule => $value) {
            if ($rule === 'label') {
                continue;
            }

            if ($value === true) {
                $rules[] = (string) $rule;
            } elseif ($value !== false && $value !== null) {
                $rules[] = (string) $rule . ':' . $value;
            }
        }

        $validateAttr = $rules !== []
            ? ' data-validate="' . $this->escapeHtmlAttr(implode('|', $rules)) . '"'
                . ' data-validate-label="' . $this->escapeHtmlAttr((string) $validation['label']) . '"'
            : '';

        $cssClass = 'nebula-control'
            . ''
            . '';

        return $this->wysiwygRenderer->render(
            $fieldId,
            $fieldName,
            (string) ($fieldValue ?? ''),
            $config,
            $validateAttr,
            $cssClass
        );
    }

    /**
     * Whether a layout section declares a resolvable snippet/template renderer.
     *
     * @param array<string, mixed> $section
     * @return bool
     */
    private function hasRenderableSection(array $section): bool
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
     * Propagate the owning module name onto a child block from its template id.
     *
     * @param \Magento\Framework\View\Element\Template $block
     * @param string $template
     * @return void
     */
    public function setModuleOnBlock(Template $block, string $template): void
    {
        if (str_contains($template, '::')) {
            $block->setData('module_name', explode('::', $template, 2)[0]);
        }
    }

    /**
     * Build the default field values map for a new (unsaved) entity.
     *
     * @return array<string, mixed>
     */
    private function getDefaults(): array
    {
        $defaults = [];

        foreach ($this->getAllFields() as $key => $field) {
            if (isset($field['default'])) {
                $defaults[$key] = $field['default'];
            }
        }

        return $defaults;
    }

    /**
     * Flatten every fieldset's fields into a single name => field map.
     *
     * @return array<string, array<string, mixed>>
     */
    private function getAllFields(): array
    {
        $allFields = [];

        foreach ($this->getFieldsets() as $fieldset) {
            foreach ($fieldset['fields'] ?? [] as $key => $field) {
                $allFields[$key] = $field;
            }
        }

        return $allFields;
    }
}
