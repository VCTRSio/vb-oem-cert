<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Support;

use App\Support\EntityRelation;
use App\Support\EntityType;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges. Both halves
 * now ALIAS the core registries:
 *
 *  - relation VERBS  → App\Support\EntityRelation
 *  - entity TYPES    → App\Support\EntityType (the canonical type registry)
 *
 * Every aliased value is byte-identical to the string already stored in
 * entity_references, so aliasing is a no-op on disk — source cleanliness only.
 * Neither registry is a gate: link() validates against neither.
 *
 * CORRECTION (v1.1.3): earlier releases justified redeclaring these literals by
 * asserting core had no registry for them. That was wrong on both counts —
 * App\Support\EntityType existed the whole time and simply had no adopters, and
 * App\Support\EntityRelation already carried CERTIFIES and EVIDENCE (the previous
 * note even acknowledged the values matched, then redeclared them anyway). The prior
 * code was correct and no stored data was ever affected; only the justification was
 * wrong, and the constants are now aliased as they should have been.
 *
 * CERT_SOURCE_TYPE stays a literal by design: plugin-owned source types are
 * namespaced to this plugin and have no core registry entry, because EntityType
 * catalogs the shared cross-plugin nouns rather than each plugin's own row types.
 */
final class OemCertRelation
{
    /** cert → the staff employee it certifies. */
    public const CERTIFIES = EntityRelation::CERTIFIES;

    /** cert → the vault document that is its certificate/evidence. */
    public const EVIDENCE = EntityRelation::EVIDENCE;

    public const CERT_SOURCE_TYPE = 'vb-oem-cert.certification';

    /** Stable target_type tokens — aliased to the core registry. */
    public const STAFF_TARGET_TYPE = EntityType::STAFF_EMPLOYEE;

    public const VAULT_TARGET_TYPE = EntityType::VAULT_DOCUMENT;
}
