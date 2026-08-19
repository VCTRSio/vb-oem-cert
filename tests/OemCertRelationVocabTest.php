<?php

declare(strict_types=1);

/**
 * Pins the oem-cert edge vocabulary.
 *
 * Two independent things are asserted on purpose:
 *
 *  1. The literal on-disk strings. entity_references rows already contain these
 *     exact values, so they are a data contract — if aliasing core ever changed
 *     one, that is a silent data-compatibility break and this test fails.
 *  2. The aliasing itself, so the constants cannot silently drift back to
 *     hand-rolled literals.
 *
 * Together they prove the v1.1.3 alias is byte-identical on disk.
 */

use App\Support\EntityRelation;
use App\Support\EntityType;
use Vctrs\Plugins\VbOemCert\Support\OemCertRelation;

require_once __DIR__.'/oc_bootstrap.php';

it('pins the on-disk entity-type strings the plugin writes', function () {
    expect(OemCertRelation::CERT_SOURCE_TYPE)->toBe('vb-oem-cert.certification')
        ->and(OemCertRelation::STAFF_TARGET_TYPE)->toBe('staff.employee')
        ->and(OemCertRelation::VAULT_TARGET_TYPE)->toBe('vault.document');
});

it('aliases the core EntityType registry for its target types', function () {
    expect(OemCertRelation::STAFF_TARGET_TYPE)->toBe(EntityType::STAFF_EMPLOYEE)
        ->and(OemCertRelation::VAULT_TARGET_TYPE)->toBe(EntityType::VAULT_DOCUMENT)
        ->and(EntityType::isValid(OemCertRelation::STAFF_TARGET_TYPE))->toBeTrue()
        ->and(EntityType::isValid(OemCertRelation::VAULT_TARGET_TYPE))->toBeTrue();
});

it('keeps the plugin-owned source type out of the core registry', function () {
    // Source types are namespaced to this plugin; EntityType catalogs only the
    // shared cross-plugin nouns, so this one is correctly absent.
    expect(EntityType::isValid(OemCertRelation::CERT_SOURCE_TYPE))->toBeFalse();
});

it('pins the on-disk relation verbs it writes', function () {
    expect(OemCertRelation::CERTIFIES)->toBe('certifies')
        ->and(OemCertRelation::EVIDENCE)->toBe('evidence');
});

it('aliases the core EntityRelation vocabulary for its verbs', function () {
    expect(OemCertRelation::CERTIFIES)->toBe(EntityRelation::CERTIFIES)
        ->and(OemCertRelation::EVIDENCE)->toBe(EntityRelation::EVIDENCE);
});

it('uses relation verbs core recognises as valid', function () {
    expect(EntityRelation::isValid(OemCertRelation::CERTIFIES))->toBeTrue()
        ->and(EntityRelation::isValid(OemCertRelation::EVIDENCE))->toBeTrue();
});
