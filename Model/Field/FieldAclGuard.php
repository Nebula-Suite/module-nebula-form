<?php

declare(strict_types=1);

namespace Nebula\Form\Model\Field;

use Magento\Framework\AuthorizationInterface;

/**
 * Which EAV attributes the current admin may edit.
 *
 * Magento ships exactly one field-group gate for products —
 * `Magento_Catalog::edit_product_design` — and no general mechanism, so
 * "marketing may edit product content and SEO but not price" cannot be expressed
 * with the resources Magento provides. This is that mechanism, generalised.
 *
 * Deliberately generic and empty by default. The map is a di.xml argument, so
 * the policy lives with whoever owns the permission (Nebula_Roles ships
 * price and inventory) and an extension can protect its own attributes without
 * touching the form engine. NebulaForm therefore knows *that* fields can be
 * protected without knowing *which*.
 *
 * THIS IS HALF A GATE ON ITS OWN. Hiding a field does not stop a POST, so it is
 * useless without the save-side guard that diffs the same attributes — see
 * Nebula\Roles\Plugin\ProtectProductAttributes. Core makes the same split
 * for exactly this reason, and skipping the second half is what naive versions
 * of this feature get wrong.
 */
class FieldAclGuard
{
    /** @var array<string, string>|null attribute code => acl resource, flattened once */
    private ?array $flattened = null;

    /**
     * @param array<string, array<int, string>> $protectedAttributes acl resource => attribute codes
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly array $protectedAttributes = []
    ) {
    }

    /**
     * True when the attribute is unprotected, or protected by a resource the
     * current admin holds.
     */
    public function isEditable(string $attributeCode): bool
    {
        $resource = $this->resourceFor($attributeCode);

        return $resource === null || $this->authorization->isAllowed($resource);
    }

    /**
     * The ACL resource protecting an attribute, or null when it is unprotected.
     */
    public function resourceFor(string $attributeCode): ?string
    {
        if ($this->flattened === null) {
            $this->flattened = [];
            foreach ($this->protectedAttributes as $resource => $codes) {
                foreach ((array) $codes as $code) {
                    $code = trim((string) $code);
                    if ($code !== '') {
                        $this->flattened[$code] = (string) $resource;
                    }
                }
            }
        }

        return $this->flattened[$attributeCode] ?? null;
    }

    /**
     * Attribute codes protected by a resource the current admin does NOT hold.
     *
     * The save-side guard diffs exactly this list, so both halves of the gate
     * are driven by one map and cannot disagree about what is protected.
     *
     * @return array<int, string>
     */
    public function getUneditableAttributes(): array
    {
        $out = [];

        foreach ($this->protectedAttributes as $resource => $codes) {
            if ($this->authorization->isAllowed((string) $resource)) {
                continue;
            }
            foreach ((array) $codes as $code) {
                $code = trim((string) $code);
                if ($code !== '') {
                    $out[] = $code;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
