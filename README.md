# OEM Certifications (`vb-oem-cert`)

Track staff OEM certifications, expiry dates, and compliance across all brands —
a signed, first-party **external** VCTRbase plugin extracted from the core monorepo.

- **Certifications** — per-rooftop staff certification list with computed status
  (current / expiring-soon / expired / pending), 90/60/30-day expiry alerts, and a
  per-staff profile grouped by brand.
- **Requirements** — brand certification requirements (renewal cadence, min score,
  training hours) with audited admin edit / soft-delete / restore.
- **Compliance reports** — per-brand rollups; an agency overview rolls compliance up
  across every rooftop in a group or agency.
- **Daily expiry sweep** (`vb-oem-cert/expiry-check`, `0 8 * * *`, per-tenant) marks
  expired certs, flips expiring-soon, dispatches graded alert tasks, and escalates
  lapsed certs to configured HR managers.

## Architecture

- **PHP** (`src/`) — PSR-4 root `Vctrs\Plugins\VbOemCert\`, autoloaded at runtime by the
  host `RuntimeAutoloader` (kebab of the namespace = the install slug `vb-oem-cert`).
- **UI** (`ui/entry.tsx`) — a single ESM bundle (`uiMode: module`) served over HTTP as
  `dist/entry.js`. React / ReactDOM / the host UI kit are injected via `host` at mount;
  data is fetched from the session-authed `/api/v1/oem-cert/*` surface through the
  vendored `@vctrs/plugin-ui` client kit. No Inertia, no in-tree code.
- **Migrations** (`database/migrations/`) — one per table
  (`oem_cert_alert_log`, `oem_cert_requirements`, `oem_cert_settings`,
  `oem_cert_staff_certifications`); each reproduces fail-closed tenant RLS
  (`ENABLE` + `<t>_tenant_isolation` policy + `FORCE` + `app_user` grant).

## Cross-plugin coupling

The assignable-staff picker reads the shared **staff-hub** `StaffDirectory` contract.
staff-hub stays in-tree and resolves at runtime in the shared container; the resolution
is guarded (`class_exists` + `app()->bound`) so a host without staff-hub degrades to an
empty assignable list rather than fataling.

## Development

```bash
npm install
npm run test           # Vitest — the ESM mount contract
npm run build          # → dist/entry.js
bash scripts/test-in-app.sh   # full Pest suite in a throwaway app worktree
bash scripts/build-zip.sh     # deterministic shippable ZIP
```

## License

AGPL-3.0-or-later with the VCTRbase plugin exception — see [LICENSE](LICENSE).
