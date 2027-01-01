<?php

declare(strict_types=1);

namespace Nebula\Form\Model\Form;

use Magento\Framework\Escaper;
use Magento\Framework\View\LayoutInterface;
use Nebula\Form\Block\EavForm;
use Nebula\Form\Model\Field\EavFieldRenderer;
use Nebula\Form\Model\Field\FieldNote;

/**
 * Walks an EAV form layout tree and renders it to HTML.
 *
 * Extracts what used to be a 150-line closure at the top of eav/form.phtml.
 * Node rendering delegates to per-type partials under
 * `NebulaForm/view/adminhtml/templates/eav/nodes/{row,column,section,tabs}.phtml`.
 */
class LayoutTreeRenderer
{
    /**
     * Whether the next titled section to render should start with its dialog open.
     * Reset to true at the start of each tab panel (and the top-level pass) so the
     * first section in every group is expanded by default and the rest collapse.
     */
    private bool $openNextSection = false;
    private int $tabsCount = 0;

    public function __construct(
        private readonly EavFieldRenderer $fieldRenderer,
        private readonly Escaper $escaper,
        private readonly FieldNote $fieldNote
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $tree
     */
    public function render(EavForm $block, array $tree, LayoutInterface $layout): string
    {
        $html = '';
        $this->openNextSection = true;

        foreach ($tree as $node) {
            if (!is_array($node)) {
                continue;
            }

            try {
                $html .= $this->renderNode($block, $node, $layout);
            } catch (\Throwable $e) {
                $html .= $this->renderError($e);
            }
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function renderNode(EavForm $block, array $node, LayoutInterface $layout): string
    {
        if (!$this->checkCondition($block, $node)) {
            return '';
        }

        $type = $node['type'] ?? '';

        return match ($type) {
            'row' => $this->renderRow($block, $node, $layout),
            'column' => $this->renderColumn($block, $node, $layout),
            'section' => $this->renderSection($block, $node, $layout),
            'tabs' => $this->renderTabs($block, $node, $layout),
            'overview' => $this->fieldNote->overview((array) ($node['slots'] ?? []), (string) ($node['label'] ?? 'Page overview')),
            default => $this->renderChildren($block, $node['children'] ?? [], $layout),
        };
    }

    private function renderRow(EavForm $block, array $node, LayoutInterface $layout): string
    {
        // Render each column, dropping the ones that produce no output. Columns
        // are frequently product-type conditional (e.g. Pricing for simple,
        // Configurable Variations for configurable), so on any given entity some
        // of them are empty. Keeping their fixed width would leave a dead half of
        // the page. So: collapse empty columns, and if only one column survives,
        // give it the full width instead of stranding it at half.
        $columns = [];
        foreach ($node['children'] ?? [] as $child) {
            if (!is_array($child)) {
                continue;
            }
            if (($child['type'] ?? '') === 'column') {
                if (!$this->checkCondition($block, $child)) {
                    continue;
                }
                $inner = $this->renderChildren($block, $child['children'] ?? [], $layout);
                if (trim($inner) === '') {
                    continue;
                }
                $columns[] = ['width' => (string) ($child['width'] ?? ''), 'html' => $inner];
            } else {
                $html = $this->renderNode($block, $child, $layout);
                if (trim($html) !== '') {
                    $columns[] = ['width' => '', 'html' => $html];
                }
            }
        }

        if ($columns === []) {
            return '';
        }

        if (count($columns) === 1) {
            return '<div class="w-full mb-6">' . $columns[0]['html'] . '</div>';
        }

        $inner = '';
        foreach ($columns as $col) {
            $inner .= '<div class="' . $this->widthClass($col['width']) . '">' . $col['html'] . '</div>';
        }

        return '<div class="flex flex-col lg:flex-row w-full gap-6 mb-6">' . $inner . '</div>';
    }

    private function renderColumn(EavForm $block, array $node, LayoutInterface $layout): string
    {
        $inner = $this->renderChildren($block, $node['children'] ?? [], $layout);
        if (trim($inner) === '') {
            return '';
        }

        return '<div class="' . $this->widthClass((string) ($node['width'] ?? '')) . '">' . $inner . '</div>';
    }

    private function widthClass(string $width): string
    {
        return match ($width) {
            '1/2' => 'w-full lg:w-1/2',
            '1/3' => 'w-full lg:w-1/3',
            '2/3' => 'w-full lg:w-2/3',
            '1/4' => 'w-full lg:w-1/4',
            '3/4' => 'w-full lg:w-3/4',
            default => 'flex-1 min-w-0',
        };
    }

    private function renderSection(EavForm $block, array $node, LayoutInterface $layout): string
    {
        $label = (string) ($node['label'] ?? '');
        $isRendererOnly = !empty($node['renderer']) && $label === '';

        $body = '';

        if (!empty($node['renderer'])) {
            $body .= $block->renderSection($node);
        } elseif (!empty($node['children'])) {
            foreach ($node['children'] as $child) {
                if (!is_array($child)) {
                    continue;
                }

                $childType = $child['type'] ?? '';

                if ($childType === 'fields' && !empty($child['fields'])) {
                    $body .= $this->renderFields($block, $child['fields'], $layout);
                } elseif ($childType === 'snippet' && !empty($child['renderer'])) {
                    if ($this->snippetApplies($block, $child)) {
                        $body .= $block->renderSection($child);
                    }
                } else {
                    $body .= $this->renderNode($block, $child, $layout);
                }
            }
        } elseif (!empty($node['fields'])) {
            $body .= $this->renderFields($block, $node['fields'], $layout);
        } elseif (!empty($node['groups'])) {
            $codes = [];
            foreach ($node['groups'] as $groupCode) {
                foreach ($block->getGroupAttributes((string) $groupCode) as $attribute) {
                    $codes[] = (string) $attribute->getAttributeCode();
                }
            }
            $body .= $this->renderFields($block, $codes, $layout);
        }

        // Nothing in the section applies to this entity (a product type outside every field's apply_to).
        if ($isRendererOnly || trim($body) === '') {
            return $body;
        }

        $body = $this->placements($node) . $body;

        // A section without a title is not a closable panel; render it as a plain card.
        if ($label === '') {
            return '<div class="nebula-panel mb-6">'
                . '<div class="nebula-panel__body">' . $body . '</div></div>';
        }

        // Each titled section is a native <details>/<summary> disclosure panel (no JS —
        // the browser owns open/close, keyboard and a11y). Fields live inside the panel but
        // remain in the surrounding <form>, so they still submit when it is collapsed (a
        // closed <details> hides its content but does not disable the controls). Explicit
        // "open" in the JSON wins; otherwise the first titled section of the group opens and
        // the rest start collapsed, keeping the page uncluttered. See .nebula-panel CSS.
        $open = array_key_exists('open', $node) ? (bool) $node['open'] : $this->openNextSection;
        $this->openNextSection = false;

        $labelHtml = $this->escaper->escapeHtml($block->translate($label));

        return $this->panel(
            $labelHtml,
            '<div class="nebula-panel__body">' . $body . '</div>',
            $open,
            (string) ($node['id'] ?? '')
        );
    }

    /**
     * The schematics a section shows above its fields, one per storefront slot they fill.
     *
     * @param array<string, mixed> $node
     * @return string
     */
    private function placements(array $node): string
    {
        $figures = '';
        foreach ((array) ($node['placements'] ?? []) as $placement) {
            if (is_array($placement)) {
                $figures .= $this->fieldNote->schematic($placement);
            }
        }

        return $figures === '' ? '' : '<div class="nebula-placements">' . $figures . '</div>';
    }

    /**
     * Render attribute fields in one field grid, or nothing when none of them renders.
     *
     * @param EavForm $block
     * @param array<int, mixed> $codes
     * @param LayoutInterface $layout
     * @return string
     */
    private function renderFields(EavForm $block, array $codes, LayoutInterface $layout): string
    {
        $html = '';
        foreach ($codes as $attrCode) {
            $html .= $this->fieldRenderer->render($block, (string) $attrCode, $layout);
        }

        return trim($html) === '' ? '' : '<div class="nebula-form-fields">' . $html . '</div>';
    }

    /**
     * A snippet slot that names its `attribute` renders only where that attribute's apply_to
     * admits the product type, as a plain field does.
     *
     * @param EavForm $block
     * @param array<string, mixed> $snippet
     * @return bool
     */
    private function snippetApplies(EavForm $block, array $snippet): bool
    {
        return empty($snippet['attribute']) || $block->attributeAppliesToType((string) $snippet['attribute']);
    }

    /**
     * The "Additional attributes" panel: admin-hidden attributes the form lists, shown read-only.
     */
    public function renderHiddenAttributes(EavForm $block, LayoutInterface $layout): string
    {
        $fields = '';
        foreach ($block->getHiddenFormAttributes() as $attribute) {
            $fields .= $block->getFieldRenderer()->render($block, (string) $attribute->getAttributeCode(), $layout);
        }
        if ($fields === '') {
            return '';
        }

        $label = $this->escaper->escapeHtml((string) __('Additional attributes'));

        return $this->panel($label, '<div class="nebula-panel__body nebula-form-fields">' . $fields . '</div>', false);
    }

    /**
     * Render a titled collapsible panel as a native <details>/<summary> card.
     * The markup is mirrored in NebulaForm form.phtml (SimpleForm path) — keep them in sync.
     *
     * @param string $labelHtml Escaped title.
     * @param string $bodyHtml
     * @param bool $open
     * @param string $sectionId
     * @return string
     */
    public function panel(string $labelHtml, string $bodyHtml, bool $open, string $sectionId = ''): string
    {
        $edit = $this->escaper->escapeHtml((string) __('Edit'));
        $close = $this->escaper->escapeHtml((string) __('Close'));

        return '<details class="nebula-panel mb-6"'
            . $this->sectionAttribute($sectionId)
            . ($open ? ' open' : '') . '>'
            . '<summary class="nebula-panel__summary">'
            . '<span class="nebula-panel__title">' . $labelHtml . '</span>'
            . '<span class="nebula-panel__meta">'
            . '<span class="nebula-panel__label-closed">' . $edit . '</span>'
            . '<span class="nebula-panel__label-open">' . $close . '</span>'
            . '<svg class="nebula-panel__chevron"'
            . ' xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">'
            . '<path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/></svg>'
            . '</span>'
            . '</summary>'
            . $bodyHtml
            . '</details>';
    }

    /**
     * The attribute that makes a tab, attribute group or panel addressable as `#section-<id>`.
     */
    private function sectionAttribute(string $id): string
    {
        return $id === '' ? '' : ' data-nebula-section="' . $this->escaper->escapeHtmlAttr($id) . '"';
    }

    private function renderTabs(EavForm $block, array $node, LayoutInterface $layout): string
    {
        $children = $node['children'] ?? [];
        $nav = '';
        $panels = '';
        // Ids tie a button to its panel, so the validator can show the tab that holds an invalid field.
        $tabsId = 'nebula-tabs-' . ++$this->tabsCount;

        $i = -1;
        foreach ($children as $tab) {
            if (!is_array($tab) || !$this->checkCondition($block, $tab)) {
                continue;
            }
            // Numbered over the tabs that render, so a hidden tab leaves no gap for activeTab to land in.
            $i++;
            // Each tab is its own group: the first titled section inside it opens by default.
            $this->openNextSection = true;
            $tabLabel = (string) ($tab['label'] ?? ('Tab ' . ($i + 1)));
            $tabId = $tabsId . '-tab-' . $i;
            $nav .= '<button type="button" id="' . $tabId . '-button" @click="activeTab = ' . (int) $i . '"'
                . $this->sectionAttribute((string) ($tab['id'] ?? ''))
                . ' :class="activeTab === ' . (int) $i
                . ' ? \'is-active\' : \'\'"'
                . ' class="nebula-tab">'
                . $this->escaper->escapeHtml($block->translate($tabLabel))
                . '</button>';

            $panelBody = '';
            if (!empty($tab['renderer'])) {
                $panelBody = $block->renderSection($tab);
            } elseif (!empty($tab['fields'])) {
                $panelBody = '<div class="nebula-panel">'
                    . '<div class="nebula-panel__body nebula-form-fields">';
                foreach ($tab['fields'] as $attrCode) {
                    $panelBody .= $this->fieldRenderer->render($block, (string) $attrCode, $layout);
                }
                $panelBody .= '</div></div>';
            } elseif (!empty($tab['children'])) {
                $panelBody = $this->renderChildren($block, $tab['children'], $layout);
            } elseif (!empty($tab['groups'])) {
                $panelBody = '<div class="nebula-panel">'
                    . '<div class="nebula-panel__body nebula-form-fields">';
                foreach ($tab['groups'] as $groupCode) {
                    foreach ($block->getGroupAttributes((string) $groupCode) as $attribute) {
                        $panelBody .= $this->fieldRenderer->render($block, (string) $attribute->getAttributeCode(), $layout);
                    }
                }
                $panelBody .= '</div></div>';
            } elseif (!empty($tab['remainingGroups'])) {
                // Attribute groups not mapped to any tab (and not excluded) land here, inside this
                // one tab — instead of being rendered globally below every tab (eav/form.phtml).
                $panelBody = $this->renderRemainingGroups($block, $layout);
            }

            $panels .= '<div id="' . $tabId . '-panel" data-nebula-tab-panel="' . (int) $i . '"'
                . $this->sectionAttribute((string) ($tab['id'] ?? ''))
                . ' x-show="activeTab === ' . (int) $i . '">' . $panelBody . '</div>';
        }

        return '<div x-data="{ activeTab: 0 }" class="mb-6">'
            . '<nav class="nebula-tabs" aria-label="Section Tabs">' . $nav . '</nav>'
            . '<div class="mt-4">' . $panels . '</div>'
            . '</div>';
    }

    /**
     * Render the attribute groups that no tab/section claimed, as a sub-tab strip, for placement
     * inside a single designated tab (the form JSON marks that tab with "remainingGroups": true).
     */
    private function renderRemainingGroups(EavForm $block, LayoutInterface $layout): string
    {
        $groups = array_values($block->getRemainingAttributeGroups());
        if ($groups === []) {
            return '<p class="nebula-empty-hint">'
                . $this->escaper->escapeHtml((string) __('No additional attributes for this product.'))
                . '</p>';
        }

        $groupCodes = array_keys($block->getRemainingAttributeGroups());
        $nav = '';
        $panels = '';
        $groupsId = 'nebula-attr-groups-' . ++$this->tabsCount;
        foreach ($groups as $i => $group) {
            $groupId = $groupsId . '-tab-' . $i;
            $sectionAttribute = $this->sectionAttribute((string) ($groupCodes[$i] ?? ''));
            $nav .= '<button type="button" id="' . $groupId . '-button" @click="activeAttrTab = ' . (int) $i . '"'
                . $sectionAttribute
                . ' :class="activeAttrTab === ' . (int) $i
                . ' ? \'is-active\' : \'\'"'
                . ' class="nebula-tab">'
                . $this->escaper->escapeHtml($block->translate((string) ($group['label'] ?? '')))
                . '</button>';

            $fields = '';
            foreach ($group['attributes'] as $attribute) {
                $fields .= $this->fieldRenderer->render($block, (string) $attribute->getAttributeCode(), $layout);
            }
            $panels .= '<div id="' . $groupId . '-panel" data-nebula-tab-panel="' . (int) $i . '"'
                . $sectionAttribute
                . ' x-show="activeAttrTab === ' . (int) $i . '">'
                . '<div class="nebula-panel">'
                . '<div class="nebula-panel__body nebula-form-fields">' . $fields . '</div></div></div>';
        }

        return '<div x-data="{ activeAttrTab: 0 }">'
            . '<nav class="nebula-tabs" aria-label="Additional Attribute Groups">' . $nav . '</nav>'
            . '<div class="mt-4">' . $panels . '</div>'
            . '</div>';
    }

    private function renderChildren(EavForm $block, array $children, LayoutInterface $layout): string
    {
        $html = '';

        foreach ($children as $child) {
            if (is_array($child)) {
                $html .= $this->renderNode($block, $child, $layout);
            }
        }

        return $html;
    }

    /**
     * Condition format: {"field_name": "value"}, {"field_name": ["val1", "val2"]},
     * or {"field_name": {"notIn": ["val1", "val2"]}}.
     */
    private function checkCondition(EavForm $block, array $node): bool
    {
        if (empty($node['condition'])) {
            return true;
        }

        foreach ($node['condition'] as $field => $expected) {
            $actual = $block->getFieldValue((string) $field);

            if (is_array($expected) && array_key_exists('notIn', $expected)) {
                if (in_array((string) $actual, array_map('strval', (array) $expected['notIn']), true)) {
                    return false;
                }
            } elseif (is_array($expected)) {
                if (!in_array((string) $actual, array_map('strval', $expected), true)) {
                    return false;
                }
            } else {
                if ((string) $actual !== (string) $expected) {
                    return false;
                }
            }
        }

        return true;
    }

    private function renderError(\Throwable $e): string
    {
        return '<div class="nebula-alert nebula-alert--error mb-6">'
            . '<strong>Render error:</strong> '
            . $this->escaper->escapeHtml($e->getMessage())
            . '<br><code>'
            . $this->escaper->escapeHtml($e->getFile() . ':' . $e->getLine())
            . '</code></div>';
    }
}
