# Changelog

All notable changes to `vb-oem-cert` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

## [1.1.4] - 2026-12-26

### Fixed

- **Recording the same certification twice returns a clear 409 instead of a 500.** The same goes for
  an admin edit or a restore that would create a duplicate.
- **A deleted certification can be recorded again.** The unique index covered deleted rows too. A
  migration limits it to active ones; no data changes.

## [1.1.3] - 2026-08-19

Source-hygiene release. No behaviour change, no schema change, no stored-data change.

### Changed

- **Relation vocabulary now aliases core.** `OemCertRelation::CERTIFIES` and `::EVIDENCE` reference
  `App\Support\EntityRelation`'s constants instead of redeclaring their string literals.
  As with the entity types, the values are byte-identical to what is already stored in
  `entity_references.relation`, so this is a no-op on disk. The 1.1.2 note already acknowledged these values matched core's shared vocabulary, then
  redeclared them anyway; they are now aliased.

- **Entity-type constants now alias core.** `OemCertRelation::STAFF_TARGET_TYPE` and `::VAULT_TARGET_TYPE` reference `App\Support\EntityType`'s
  constants instead of redeclaring their string literals. The values are byte-identical to
  what is already stored in `entity_references`, so this is a no-op on disk — no migration
  required. `CERT_SOURCE_TYPE` remains a literal: plugin-owned source types are namespaced to this plugin and have no core registry entry, since `EntityType` catalogs the shared cross-plugin nouns rather than each plugin's own row types.

### Fixed

- **Corrects an inaccurate note shipped in earlier releases.** They justified leaving the
  entity-type constants plugin-local by stating core had no registry for them. That was
  wrong on both counts: `App\Support\EntityType` already existed and simply had no adopters
  anywhere in core or the plugin fleet, and `App\Support\EntityRelation` had already been
  given these very verbs. The notes are corrected in `OemCertRelation`'s docblock and both sets
  of constants are now aliased to their registries as they should have been. Documentation
  only — the prior code was correct and no stored data was ever affected.

### Added

- Vocabulary coverage pinning the literal on-disk strings for **both** the entity types and
  the relation verbs, asserting the `EntityType` and `EntityRelation` aliasing, asserting the
  verbs are `EntityRelation::isValid()`, and asserting the plugin-owned source type is
  correctly *absent* from the core registry. Pinning the literal alongside the alias is what
  proves the change is byte-identical on disk.

## [1.1.2] - 2026-08-06

### Added

- **Live PII-gated staff email via the core `StaffDirectory` `work_email` seam.**
  The staff-detail response now resolves the staff member's work email at read
  time through `StaffDirectory::lookup(..., includePii: true)` — only when the
  caller holds `staff.pii.view.rooftop` (checked via `PermissionResolver::grants`).
  `work_email` is the only PII field the seam exposes; `personal_email` is never
  returned. Resolution degrades to `null` when staff-hub is unavailable or the
  cert carries no `staff_id`.

### Changed

- **Staff-detail email is now gated by `staff.pii.view.rooftop`.** Previously the
  endpoint returned the cached `staff_email` to any viewer with certification
  read access — an unintended PII leak. Callers without the ability now receive
  `email: null`.

### Removed

- **Denormalized `staff_email` column (full purge).** The cached
  `oem_cert_staff_certifications.staff_email` column is dropped via a new guarded,
  reversible migration; the field is removed from the model, the store/update
  write paths, and the `StoreCertificationRequest` validation rules. The
  create/edit form's "Work Email" input field is removed from the UI.

### Fixed

- **UI: certificate/evidence vault picker error handling.** The vault-document
  picker's PUT no longer swallows failures in an empty `.catch()`. The `<select>`
  is now disabled while a save is in flight (guarding against a double-fire), and
  a failed save reverts the control to its previous value and surfaces a visible
  error message (plus a `console.error`) instead of silently snapping back.

### Changed

- **`OemCertDirectory` defense-in-depth projection.** `certificationsFor()` now
  applies a `->select(SAFE_FIELDS)` at the SQL layer so PII columns
  (`staff_name` / `staff_email` / `department` / `notes`) never enter memory,
  in addition to the existing PHP-side `only(SAFE_FIELDS)` projection.

### Tests

- Strengthened the directory PII-absence test to bind to the `SAFE_FIELDS`
  constant, assert the row carries exactly that key set (count match), and
  explicitly assert the absence of each PII field.
- Added a vault-evidence idempotency test: re-pointing evidence to the same
  vault document id does not create a duplicate `entity_reference` edge.

## [1.1.0] - 2026-08-04

### Added

- **Cross-plugin linking (Additive, zero core changes).** Certifications now
  participate in the host's `entity_references` graph without altering any
  existing column or behavior:
  - A `certifies` edge (`vb-oem-cert.certification` → `staff.employee`) is
    written when a certification is created with a staff id, wrapped in a
    transaction alongside the create.
  - Vault evidence linking: a new `GET /api/v1/oem-cert/vault-documents` picker
    lists eligible vault documents (via the read-only `VaultDirectory` seam,
    degrading to an empty list when the vault plugin is unavailable), and an
    `evidence` edge (`vb-oem-cert.certification` → `vault.document`) is
    written / re-pointed / unlinked when a certification's `vaultDocumentId` is
    set, changed, or cleared. The certifications list and per-staff views now
    resolve and display the linked certificate document.
  - `OemCertDirectory` — a new PII-free read seam (`isCertified`,
    `certificationsFor`) exposing only safe fields
    (`id, brand, certification_name, status, expiry_date, requirement_id`) for
    other plugins to consume.
- UI: a vault-document picker and a certificate/evidence affordance on the
  certification detail surface.

## [1.0.0] - 2026-07-15

### Added

- Initial extraction of the in-tree `oem-cert` plugin into a standalone, signed,
  first-party external plugin (`Vctrs\Plugins\VbOemCert`).
- ESM `uiMode: module` UI (`dist/entry.js`) covering the certifications list,
  requirements, and per-staff detail views, served from the session-authed
  `/api/v1/oem-cert/*` surface.
- Four authored migrations reproducing the reference tables with fail-closed
  tenant RLS (`oem_cert_alert_log`, `oem_cert_requirements`, `oem_cert_settings`,
  `oem_cert_staff_certifications`), including a fix that drops the mis-named
  baseline policy `oem_cert_staff_certs_tenant_isolation`.
- Daily per-tenant `vb-oem-cert/expiry-check` cron (expiry sweep, graded
  90/60/30-day alerts, manager escalation).
- Compliance reports, cross-rooftop agency overview, and audited admin
  edit / soft-delete / restore for certifications and requirements.
