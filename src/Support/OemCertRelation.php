<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Support;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges.
 * Values intentionally match core App\Support\EntityRelation's shared vocabulary
 * ('certifies'/'evidence'); link() does not validate against the core enum, so we
 * redeclare here to keep this Expand pass self-contained and zero-core.
 */
final class OemCertRelation
{
    /** cert → the staff employee it certifies. */
    public const CERTIFIES = 'certifies';

    /** cert → the vault document that is its certificate/evidence. */
    public const EVIDENCE = 'evidence';

    public const CERT_SOURCE_TYPE = 'vb-oem-cert.certification';

    public const STAFF_TARGET_TYPE = 'staff.employee';

    public const VAULT_TARGET_TYPE = 'vault.document';
}
