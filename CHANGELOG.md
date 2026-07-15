# Changelog

All notable changes to `vb-oem-cert` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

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
