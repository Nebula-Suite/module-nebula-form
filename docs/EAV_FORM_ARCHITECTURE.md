# NebulaForm EAV Form Architecture

This document describes the architecture of the Nebula EAV form system used for entity editing pages (products, categories, customers) in the Magento admin.

## Overview

The Nebula EAV form replaces Magento's legacy UI Component (`uiComponent`) and `Magento_Ui` forms with a lightweight Alpine.js-driven layout. The form is defined in a JSON file, rendered server-side via PHP, and made interactive using Alpine.js for state management and Tailwind CSS for styling.

## Core Components

### 1. Block: `Nebula\Form\Block\EavForm`

The PHP block that backs the form template. It:

- Loads the JSON form definition from the module's `form/` directory (e.g., `catalog_product_edit_refresh.json`)
- Resolves the Magento entity (product, category, customer) and its EAV attribute set
- Provides helpers for field rendering: `getAttribute()`, `getFieldValue()`, `getFieldType()`, `getAttributeOptions()`, `getGroupAttributes()`, `getRemainingAttributesFlat()`
- Resolves custom field renderers and snippet renderers
- Exposes `getFormKey()`, `getSaveUrl()`, `getBackUrl()`, `getDeleteUrl()`, `getEntityId()`, `isNewEntity()`

### 2. Form Definition JSON

Located at `view/adminhtml/form/{form_id}.json` inside the module that owns the form (e.g., `NebulaCatalog`).

The JSON defines:
- `id`: unique form identifier (used as part of localStorage keys)
- `entity`: the Magento entity type (`catalog_product`, `catalog_category`, `customer`)
- `settings`: `title`, `saveUrl`, `backUrl`, `deleteUrl`, `fieldPrefix`, `identifierField`, `sidebarRenderer`
- `layout`: array of layout nodes that describe the form structure
- `excludeGroups`: EAV attribute group codes to exclude from the "remaining attributes" fallout

#### Layout Node Types

| Type | Purpose |
|------|---------|
| `tabs` | Renders a tabbed interface. Tab state persists to `localStorage`. |
| `section` | A bordered card with an optional heading. Can contain `fields`, `groups`, or `children`. |
| `row` | Horizontal flex row for side-by-side content. |
| `column` | Flex column inside a row. Accepts `width` (`1/2`, `1/3`, etc.). |

Sections (and tabs) can declare content via:
- `"fields": ["attr_code", ...]`: explicit list of EAV attribute codes
- `"groups": ["group_code"]`: all attributes belonging to a Magento attribute group
- `"renderer": "snippet.id"`: a custom Nebula snippet block
- `"children": [...]`: nested layout nodes
- `"remainingGroups": true`: (tabs only) fill this tab with the **leftover attribute groups**: any
  group not placed by `fields`/`groups`/`children` anywhere in the layout and not in `excludeGroups`.
  Without this flag those groups fall out globally below the tabs (see §3). Put it on exactly ONE
  tab (e.g. an "Attributes" tab) so the leftover groups render there instead of under every tab.

#### Example

```json
{
  "id": "catalog_product_edit_refresh",
  "entity": "catalog_product",
  "settings": {
    "title": "Product",
    "fieldPrefix": "product",
    "identifierField": "id"
  },
  "excludeGroups": ["general"],
  "layout": [
    {
      "id": "main_tabs",
      "type": "tabs",
      "children": [
        {
          "id": "general_tab",
          "type": "section",
          "label": "General",
          "fields": ["name", "status", "price"]
        }
      ]
    }
  ]
}
```

### 3. Main Template: `eav/form.phtml`

The primary rendering template. Responsible for:

1. **Pre-scanning** the layout for a top-level `tabs` node to enable the sticky combined header.
2. **Rendering the sticky header** containing:
   - Row 1: entity name (H1), status badge, subtitle, Back/Delete/Save & Continue/Save buttons.
   - Row 2 (if tabs exist): tab navigation buttons inside their own Alpine component, synced to the tabs panels component via the `nebula-tab-change` window event.
3. **Rendering the form** via the recursive `$renderNode` closure, which handles all layout node types.
4. **Rendering remaining attribute groups** (groups not placed in the layout, minus `excludeGroups`).
   By default these render as a fallout section AFTER the layout. **Gotcha:** on a tabbed form that
   fallout sits OUTSIDE the tabs, so it shows under *every* tab. To avoid that, flag one tab with
   `"remainingGroups": true` (above); `EavForm::layoutConsumesRemainingGroups()` then suppresses the
   global fallout and `LayoutTreeRenderer` renders the groups inside that tab instead.

#### Sticky Header Architecture

The sticky header is a single `sticky top-0 z-30` element containing two rows:

```
┌─────────────────────────────────────────────────────────┐  ← sticky top-0
│  [Entity Name]  [Status Badge]           [Back | Save]  │  ← action row
│  [General] [Content] [Commerce] ...                     │  ← tab nav row
└─────────────────────────────────────────────────────────┘
```

The tab nav row has its own Alpine component (`x-data`) with `activeTab` state. It communicates with the tabs panels component (rendered inside the form below) via a custom DOM event:

```javascript
// Sticky nav fires when a tab is clicked
window.dispatchEvent(new CustomEvent('nebula-tab-change', {
    detail: { key: storageKey, index: i }
}));

// Tabs panels component listens
window.addEventListener('nebula-tab-change', function(e) {
    if (e.detail.key === self.storageKey) self.activeTab = e.detail.index;
});
```

Both components also sync their active state bidirectionally via this event. Tab selection is persisted to `localStorage` using the storage key.

**Why two separate Alpine components instead of one?**
The sticky header and the tabs panels component are in different parts of the DOM tree. The sticky header is outside the form element; the panels are inside. Sharing state via a window event avoids the need to lift Alpine state up to a common ancestor, which would require restructuring the entire template.

#### Tab Nav HTML Pattern

The sticky tab nav emits this exact pattern to remain compatible with the `form-with-drawer.phtml` post-processing regex:

```html
<div x-data="{...}">
  <div class="border-b border-gray-200">
    <nav class="flex gap-1" aria-label="Section Tabs">
      <button ...>Tab Label</button>
    </nav>
  </div>
</div>
```

The outer `x-data` div wraps the inner div/nav. Alpine's scope chain means buttons inside the nav can access the parent div's `selectTab()` and `activeTab` properties. The inner `<div class="border-b border-gray-200"><nav ...>` pattern is intentionally kept identical to the non-sticky inline nav, so that `form-with-drawer.phtml`'s regex injection continues to work without modification.

#### Tabs Component (in `$renderNode`)

When a top-level tabs node matches the pre-scanned `$stickyTabsKey`, its nav is suppressed (`$hasStickyNav = true`) since the sticky header already owns it. Only the tab panels (`x-show="activeTab === i"`) are rendered.

The tabs component listens for and dispatches `nebula-tab-change` events, keeping itself in sync with the sticky nav.

### 4. Category Drawer Template: `eav/form-with-drawer.phtml`

Used exclusively for category edit pages. It:

1. Captures `form.phtml` output via `ob_start()`.
2. Injects a "Browse Category Tree" toggle button into the tab nav bar using two `preg_replace_callback` calls:
   - First regex modifies the nav container div to support `flex items-center justify-between` layout.
   - Second regex injects the button after `</nav>` (with limit 1, targeting only the tab nav bar).
3. Renders the category tree as a slide-in drawer (`<aside>` with Alpine `nebulaCategoryDrawer` component).

The drawer state (open/closed) is persisted to `localStorage` using a key derived from the form ID.

## H1 / Page Title Handling

Magento's standard layout moves `page.title` into `.nebula-page-actions` via `default.xml`. On EAV form pages the Nebula sticky header renders its own H1, so `page.title` is removed entirely from the layout to avoid a duplicate:

```xml
<!-- catalog_product_edit.xml / catalog_category_edit.xml -->
<referenceBlock name="page.title" remove="true"/>
```

`.nebula-page-actions` is hidden on these pages via a body-class rule in `app.css`:

```css
body.catalog-product-edit .nebula-page-actions,
body.catalog-category-edit .nebula-page-actions {
    display: none;
}
```

## Scope Switcher Slot

Magento core adds a `Magento\Backend\Block\Store\Switcher` block to `page.main.actions` on both product and category edit pages. Nebula moves each into the EAV form block as a named child so it renders inline in the sticky header Row 1:

```xml
<!-- catalog_product_edit.xml -->
<move element="store_switcher" destination="nebula.catalog_product_edit" as="scope_switcher"/>

<!-- catalog_category_edit.xml -->
<move element="category.store.switcher" destination="nebula.catalog_category_edit" as="scope_switcher"/>
```

In `form.phtml`, the slot is rendered between the entity title and the action buttons:

```php
$scopeSwitcherHtml = $block->getChildHtml('scope_switcher');
```

Any future entity type that adds a store switcher block with alias `scope_switcher` as a child of its EAV form block will have it appear inline automatically.

## Content Area Layout

EAV form pages use a zero-padding content area so the sticky header can be full-width without negative margins:

```css
body.catalog-product-edit .nebula-content,
body.catalog-category-edit .nebula-content {
    padding: 0;
}
```

The sticky header uses the `.nebula-form-header` component class which applies `margin-left: calc(-1 * var(--nebula-spacing-xl))` by default (for entity types that still have container padding, such as customers). The body-class override resets this to zero for product/category pages.

Section cards use the `.nebula-section-card` component class. On zero-padding EAV pages, a body-class rule restores horizontal margin equal to the container padding:

```css
body.catalog-product-edit .nebula-section-card,
body.catalog-category-edit .nebula-section-card {
    margin-left: var(--nebula-spacing-xl);
    margin-right: var(--nebula-spacing-xl);
}
```

This keeps section card content horizontally aligned with the sticky header title text.

## CSS Build

The theme CSS uses Tailwind v4. Source file: `web/css/source/app.css`. Compiled output: `web/css/dist/app.css`.

Build command (run from the `web/` directory):

```bash
node_modules/.bin/tailwindcss -i css/source/app.css -o css/dist/app.css --minify
```

The Tailwind scanner is configured in `app.css` to scan all template and code files:

```css
@source "../../../**/*.{phtml,xml,js,json}";
@source "../../../../module-*/**/*.{phtml,php,js,json}";
```

Any new Tailwind utility class used in a template or PHP file requires a rebuild of `dist/app.css`.

## Layout XML: `admin-1column.xml`

Located at `src/theme-adminhtml-nebula/Magento_Theme/page_layout/override/base/admin-1column.xml`.

The two intermediate layout containers `admin.scope.col.wrap` and `main.col` have no `htmlTag` attribute, so they produce no HTML wrapper elements. This keeps the DOM clean inside `.nebula-page-container`. Third-party modules can still reference these containers by name in their layout XML. They simply have no visual output.

## Field Rendering

Each EAV attribute renders via the `$renderField` closure in `form.phtml`. Supported field types:

| Type | Input |
|------|-------|
| `text` | `<input type="text">` with Alpine `nebulaField_text` component |
| `textarea` / `wysiwyg` | `<textarea>` with Alpine `nebulaField_textarea` component |
| `select` | `<select>` with Alpine `nebulaField_select` component |
| `multiselect` | Searchable multiselect via `NebulaComponent` snippet |
| `toggle` | Toggle switch button with Alpine `nebulaField_toggle` component |
| `date` | `<input type="date">` with Alpine `nebulaField_date` component |
| `number` | `<input type="number">` with Alpine `nebulaField_number` component |
| `image` | File input with preview |
| `hidden` | `<input type="hidden">` (no label or wrapper) |
| `skip` | Not rendered |

### Field Overrides

The JSON definition can override field behaviour using the `$remove` directive:

```json
{
  "fieldOverrides": {
    "some_attribute": { "$remove": true }
  }
}
```

## Adding a New Form

1. Create the JSON definition at `view/adminhtml/form/{form_id}.json` in your module.
2. Create a block class extending `\Nebula\Form\Block\EavForm` and override `getFormId()`.
3. Add a layout XML file that references your block with the `eav/form.phtml` template.
4. If the entity is a category, use `eav/form-with-drawer.phtml` from `NebulaCatalog` instead.

## Extending a form from another module (add a tab/section without owning the JSON)

The form definition is resolved through `Nebula\Component\Api\V1\DefinitionResolverInterface::resolve($type, $id)`.
A separate module can **append** to a form it doesn't own by plugging an `afterResolve` onto that
interface. E.g. Nebula Translate adds a "Translate" tab to `catalog_product_edit_tabs`:

```php
public function afterResolve(DefinitionResolverInterface $s, array $result, string $type, string $id): array
{
    if ($type !== 'form' || $id !== 'catalog_product_edit_tabs' || !$this->featureOn()) {
        return $result;
    }
    foreach ($result['layout'] as &$node) {
        if (($node['type'] ?? '') === 'tabs') {
            $node['children'][] = ['id' => 'my_tab', 'label' => 'My Tab',
                'children' => [['type' => 'section', 'renderer' => 'snippet.my_snippet']]];
            break;
        }
    }
    unset($node);
    return $result;
}
```

The tab's content is usually a snippet (`"renderer": "snippet.<id>"`). **Register the snippet
ViewModel in your module's GLOBAL `etc/di.xml`** (the `SnippetViewModelRegistry` `viewModels` array),
NOT `etc/adminhtml/di.xml`. Area-scoped array arguments do not merge into that shared registry, and
the symptom is that *every other* snippet on the page errors "view_model was not injected". The form
definition is cached (`nebula_definitions`); the plugin runs after the cached array is returned, so
it re-appends each request. Flush `config`/`nebula_definitions` after editing the di wiring. This
keeps the feature fully optional: with the module absent the tab is never added.
