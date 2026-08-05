# Changelog

All notable changes to `vb-oem-cert` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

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
