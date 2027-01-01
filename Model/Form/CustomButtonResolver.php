<?php

declare(strict_types=1);

namespace Nebula\Form\Model\Form;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;

/**
 * Resolves a form definition's `settings.buttons` into the toolbar entries the
 * shell renders beside Back / Delete / Save.
 *
 * Why this exists: the shell used to hard-code its action set, so any button a
 * core `Widget\Form\Container` added had nowhere to go, and the conversion
 * dropped it silently. Delete User, Force Sign-In and Save in New Attribute Set
 * all disappeared that way. A definition-driven list means an unusual page can
 * keep its unusual button without the shell knowing anything about it.
 *
 * Three shapes, because the core buttons come in three kinds:
 *
 *   - a link            `{"label": "…", "url": "route/to/action"}`
 *   - a bare POST       adds `"method": "post"` — a synthetic form carrying the
 *                       form key and the record id, for controllers that act on
 *                       an id alone
 *   - a form submit     `{"submitsForm": true, "action": "route"}` — retargets
 *                       the edit form itself, for controllers that need the
 *                       fields (core's user delete verifies `current_password`
 *                       out of the form it was posted from)
 *   - a modal submit    adds `"target": "modal"` — the same submit, but landing
 *                       in an iframe inside a dialog rather than the window.
 *                       For a preview: core's newsletter preview opens a page,
 *                       so looking at the rendered email and coming back loses
 *                       whatever was being edited.
 *   - a save-with-back  `{"label": "…", "saveBack": "new"}` — saves the form like Save does, but
 *     button            posts `back` with that value, so a controller that reads it can send the
 *                       admin on to a new record or a duplicate. Core's Save & New and Save &
 *                       Duplicate on the product edit.
 *   - a client-side     `{"label": "…", "emits": "some-event"}` — goes nowhere
 *     button            and posts nothing, it only announces that it was
 *                       pressed. The event bubbles to window, so a panel
 *                       rendered anywhere on the page can open itself with
 *                       Alpine's `.window` modifier without the toolbar
 *                       knowing what it is opening. The landing page setup
 *                       drawer is the first consumer: the guidance has to be
 *                       reachable from every tab, and the toolbar is the only
 *                       part of the form that survives a tab switch.
 */
class CustomButtonResolver
{
    /** Button classes callers may ask for, mapped to the real modifier. */
    private const CLASS_MAP = [
        'primary' => 'nebula-btn nebula-btn--primary',
        'danger' => 'nebula-btn nebula-btn--danger',
        'ghost' => 'nebula-btn nebula-btn--ghost',
    ];

    public function __construct(
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $authorization,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param array<string, mixed> $definition
     * @param string|null $entityId Null or empty on a new record.
     * @return list<array{
     *     label: string,
     *     class: string,
     *     url: string,
     *     method: string,
     *     submitsForm: bool,
     *     confirm: string,
     *     confirmTitle: string,
     *     confirmText: string,
     *     danger: bool,
     *     idParam: string,
     *     id: string,
     *     emits: string,
     *     saveBack: string
     * }>
     */
    public function resolve(array $definition, ?string $entityId): array
    {
        $declared = $definition['settings']['buttons'] ?? [];
        if (!is_array($declared)) {
            return [];
        }

        $isNew = $entityId === null || $entityId === '';
        $idParam = $this->identifierParam($definition);
        $out = [];

        foreach ($declared as $button) {
            if (!is_array($button) || !$this->isVisible($button, $isNew)) {
                continue;
            }

            $label = (string) ($button['label'] ?? '');
            if ($label === '') {
                continue;
            }

            $buttonIdParam = (string) ($button['idParam'] ?? $idParam);
            $emits = $this->eventName((string) ($button['emits'] ?? ''));
            // A client-side button cannot also submit: there is nowhere to submit to.
            $saveBack = $emits === '' ? $this->backValue((string) ($button['saveBack'] ?? '')) : '';
            $submitsForm = $emits === '' && $saveBack === '' && (bool) ($button['submitsForm'] ?? false);
            $route = (string) ($submitsForm ? ($button['action'] ?? '') : ($button['url'] ?? ''));

            // Every other shape needs somewhere to go. A button with neither is a
            // declaration that does nothing, and rendering it would be worse than
            // dropping it: an admin would press it and read the silence as a bug.
            if ($emits === '' && $saveBack === '' && $route === '') {
                continue;
            }

            // A form submit posts the id as a field, so it must not also be a
            // route param; anything else carries it in the URL.
            $params = ($submitsForm || $isNew) ? [] : [$buttonIdParam => (string) $entityId];
            $class = (string) ($button['class'] ?? 'ghost');

            $out[] = [
                'label' => $label,
                'class' => self::CLASS_MAP[$class] ?? self::CLASS_MAP['ghost'],
                'url' => $emits === '' && $saveBack === '' ? $this->url->getUrl($route, $params) : '',
                'method' => strtolower((string) ($button['method'] ?? 'get')) === 'post' ? 'post' : 'get',
                'submitsForm' => $submitsForm,
                // Only a submit can land in a modal — a plain link has nothing
                // to post — so the key is ignored without it.
                'target' => $submitsForm && (string) ($button['target'] ?? '') === 'modal'
                    ? 'modal'
                    : 'window',
                'confirm' => (string) ($button['confirm'] ?? ''),
                'confirmTitle' => (string) ($button['confirmTitle'] ?? ''),
                'confirmText' => (string) ($button['confirmText'] ?? ''),
                'danger' => $class === 'danger',
                'idParam' => $buttonIdParam,
                'id' => (string) ($entityId ?? ''),
                'emits' => $emits,
                'saveBack' => $saveBack,
            ];
        }

        return $out;
    }

    /**
     * A DOM event name, or '' if the declaration is not one.
     *
     * Constrained rather than passed through. The name is written into an Alpine
     * handler attribute and into a JS string literal, so an unfiltered value is an
     * injection point; no legitimate event name needs anything outside this alphabet.
     */
    private function eventName(string $declared): string
    {
        return preg_match('/^[a-z][a-z0-9-]*$/', $declared) === 1 ? $declared : '';
    }

    /**
     * A `back` value the controller reads, or '' if the declaration is not one. Written into an
     * Alpine handler, so it is held to letters like the event name.
     */
    private function backValue(string $declared): string
    {
        return preg_match('/^[a-z]+$/', $declared) === 1 ? $declared : '';
    }

    /**
     * `showWhen`: existing (default for anything acting on a record), new, or
     * always. Plus an optional `acl` resource, so a button can be hidden from
     * roles that could not use it anyway, and `ifConfig` / `unlessConfig` config
     * paths for a button that depends on a store setting.
     *
     * @param array<string, mixed> $button
     */
    private function isVisible(array $button, bool $isNew): bool
    {
        $acl = (string) ($button['acl'] ?? '');
        if ($acl !== '' && !$this->authorization->isAllowed($acl)) {
            return false;
        }

        $ifConfig = (string) ($button['ifConfig'] ?? '');
        if ($ifConfig !== '' && !$this->scopeConfig->isSetFlag($ifConfig)) {
            return false;
        }

        $unlessConfig = (string) ($button['unlessConfig'] ?? '');
        if ($unlessConfig !== '' && $this->scopeConfig->isSetFlag($unlessConfig)) {
            return false;
        }

        return match ((string) ($button['showWhen'] ?? 'existing')) {
            'always' => true,
            'new' => $isNew,
            default => !$isNew,
        };
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function identifierParam(array $definition): string
    {
        return (string) (
            $definition['settings']['identifierParam']
            ?? $definition['dataSource']['config']['identifierParam']
            ?? 'id'
        );
    }
}
