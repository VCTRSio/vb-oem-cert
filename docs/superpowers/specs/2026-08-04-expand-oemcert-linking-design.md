# vb-oem-cert Expand — Linking Design

**Status:** approved-scope, pending spec review. **Phase 4 (Expand), plugin 3 of 8** in the
marketplace-expansion order (linking-first: warranty-recall ✅ → loaner-fleet ✅ → **oem-cert** →
vendor-manager → spreadsheets → looker-studio → gbp → hrizn). Captured 2026-08-04.

Repo: `/home/carmelo/Work/VCTRS/vctrbase-plugins/vb-oem-cert` (extracted, signed, Angus-authored,
branch `feat/expand-linking`, base `c876080`). Ships as **v1.1.0**.

## Goal

Turn oem-cert's three inert/absent links into real, tenant-scoped, cross-plugin links — all
zero-core, mirroring the warranty-recall and loaner-fleet Expand passes:

- **A. Vault evidence** — wire the dead `vault_document_id` column to the host `VaultDirectory`
  read seam and a `cert → vault document` `evidence` edge, so the OEM certificate PDF becomes an
  owned, clickable artifact instead of an inert raw UUID. (UI-bearing.)
- **B. Staff `certifies` edge** — adopt `EntityReferenceService` for a `cert → staff.employee`
  `certifies` edge when a cert is employee-backed. (Server-only; **Additive** — the denormalized
  name cache is kept.)
- **C. `OemCertDirectory` read seam** — a net-new outbound, PII-free read contract
  (`isCertified` / `certificationsFor`) so sibling plugins can treat certification as a linkable
  fact rather than a siloed table.

## Recon findings that shaped this design

(Full recon: `vctrbase-php/.superpowers/sdd/oem-cert-recon.md`.)

- **Expiry adoption is DEFERRED (owner decision).** oem-cert's `ExpiryCheckJob`/`CertExpiryAlertJob`
  do four things the core `ExpiringDatasetProvider` contract cannot express: a `status`-column
  write-back (`expired`/`expiring_soon`), an `oem_cert.expired` `FeedEventRequested`, **multi-manager
  escalation** (one `TaskRequested` per id in `hrManagerJson`, `assignedTo` each — the provider
  contract has no `assignedTo` and the scheduler fires exactly one unassigned task per row/threshold),
  and its own `oem_cert_alert_log`. Adopting would force a hybrid (keep a plugin-side step + dual-write
  or repoint reports) — it would *add* glue, not remove it, and oem-cert would be the first-ever
  consumer of the seam. So the working expiry pipeline is left untouched this pass. (Unlike
  loaner-fleet, where adopt+purge was clean.)
- **Vault: read-only linking is feasible.** `vault_document_id` is written
  (`CertificationController::update` at `CertificationController.php:209`) but **never** read,
  resolved, or rendered anywhere. `VaultDirectory` (`plugins/vault/src/VaultDirectory.php`, ships
  in-host, already reachable like `StaffDirectory`) exposes read-only
  `eligibleDocuments($tt,$tid,$limit=100)` and `lookup($tt,$tid,$id)`, both returning
  `SAFE_FIELDS = [id, title, document_class, current_version]`. There is **no write seam** on
  `VaultDirectory` (document creation lives in `VaultService::addDocument`, tied to the presigned
  upload flow) — so this pass **links existing** vault documents; uploading the PDF stays vault's job.
- **Staff `certifies` is Additive-only — "Replace" is blocked.** `StaffDirectory::lookup` returns
  `department_name` but has **no email field at all** in `SAFE_FIELDS` (structurally absent, not
  merely PII-gated). Making `staff_id` the source of truth and live-resolving `staff_email` would
  require a staff-hub-side seam change (a core touchpoint). So the denormalized
  `staff_name`/`staff_email`/`department` cache is kept; we only add the id-based edge.
- **`EntityReferenceService`** (`app/Support/EntityReferenceService.php`) is the sanctioned generic
  link primitive with fail-closed RLS: `link($tt,$tid,$srcType,$srcId,$tgtType,$tgtId,$relation,$createdBy=null): string`
  (idempotent firstOrCreate), `forSource(...)`, `resolveManyForSources($tt,$tid,$srcType,array $srcIds)`,
  `forTarget(...)`, `unlink(...)`. Zero current usage by this plugin.
- **Relation vocab:** core `EntityRelation` defines `CERTIFIES='certifies'` and `EVIDENCE='evidence'`
  (semantically exact), but `link()` does not validate against it and the established Expand precedent
  (`RecallRelation`, `LoanerRelation`) is a plugin-local vocab class. We define a plugin-local
  `OemCertRelation` that **redeclares the same string values** — self-contained + zero-core, while
  staying inside the shared vocabulary.

## Owner decisions (settled in brainstorm)

- Scope: **Linking only** — components A + B + C. **Expiry adoption deferred.**
- Staff posture: **Additive** (keep the name cache; add the id edge).
- `OemCertDirectory` returns **PII-free** cert facts only (no `staff_email`/`staff_name`); a consumer
  that needs the employee resolves it through `StaffDirectory` itself.
- UI scope: **the vault picker + evidence display only.** The staff edge and the directory are
  invisible seams — no UI this pass.
- Training→cert loop: **deferred, and explicitly parked for post-phase review** — to be weighed
  against the other deferred touchpoints once all phased Expand work is complete, to decide which
  deferred items are worth building.

---

## Component A — Vault evidence linking *(UI-bearing)*

**A1. `src/Support/OemCertRelation.php`** (plugin-local relation vocab; zero-core):
- `CERTIFIES = 'certifies'`, `EVIDENCE = 'evidence'` (values match core `EntityRelation`'s shared vocab).
- `CERT_SOURCE_TYPE = 'vb-oem-cert.certification'`, `STAFF_TARGET_TYPE = 'staff.employee'`,
  `VAULT_TARGET_TYPE = 'vault.document'`.

**A2. Picker route** `GET /api/v1/oem-cert/vault-documents` (name `oem-cert.api.vault-documents`,
gated `oem_cert.manage.rooftop`): returns `app(VaultDirectory::class)->eligibleDocuments($tt,$tid,$limit)`
(SAFE_FIELDS list). Guarded by a `vaultDirectoryAvailable()` check (`class_exists` + `app()->bound`)
mirroring `CertificationController::staffDirectoryAvailable()` — degrades to an empty list when vault
is not installed, never fatals.

**A3. Edge write on manage-tier update.** In `CertificationController::update` (which already maps
`vaultDocumentId → vault_document_id` and persists it), inside the existing update path and within a
`DB::transaction`: when the resulting `vault_document_id` is non-null **and changed**, write the
`cert → vault 'evidence'` edge via `EntityReferenceService::link(...)`; when it changed from a prior
non-null value, `unlink(...)` the stale edge first. When cleared to null, `unlink` the old edge. The
column remains the fast pointer (Additive); the edge is the durable cross-plugin link.

**A4. Read enrichment.** In the read responses that list certs (`CertificationController::overview`
and `::staff`), for certs carrying a `vault_document_id`, resolve the doc via
`VaultDirectory::lookup($tt,$tid,$id)` and attach a compact `evidence` object
(`{id, title, document_class, current_version}`) to each cert in the payload — present-in-response
only (absent when unlinked or vault unavailable). Resolution is guarded by `vaultDirectoryAvailable()`.

**A5. UI (`ui/entry.tsx`).** In the certification manage/detail surface: (a) a vault-document picker
(queries `/vault-documents`, lists `{title, document_class, current_version}`, on select submits the
chosen id as `vaultDocumentId` on the existing update call); (b) a "Certificate: <title> (v<n>)"
affordance rendered from the enriched `evidence` object when present. `R.createElement` idiom, host
UI kit, no new deps. Rebuild `dist/entry.js` (gitignored — not committed).

## Component B — Staff `certifies` edge *(server-only, Additive)*

**B1.** In `CertificationController::store`, after `StaffCertification::create([...])` (unchanged —
name cache kept), when `staff_id` is present: write the `cert → staff.employee 'certifies'` edge via
`EntityReferenceService::link(...)`, inside a transaction.

**B2.** In `CertificationController::update`, if `staff_id` changes to a new non-null value, re-point
the edge (`unlink` old staff target if one existed, `link` new). (Cert soft-delete does NOT unlink —
the edge is a historical fact; `OemCertDirectory` filters currency at read time. Same call made for
loaner-fleet check-in.)

**B3.** `createdBy` = the acting user id (`TenantContext::userId()`), matching the loaner-fleet pattern.

## Component C — `OemCertDirectory` read seam *(net-new outbound, server-only)*

**C1. `src/OemCertDirectory.php`** — a sanctioned read contract for siblings, mirroring
`StaffDirectory`/`VaultDirectory` (array-returning, tenant-scoped, PII-free):
- `const SAFE_FIELDS = ['id', 'brand', 'certification_name', 'status', 'expiry_date', 'requirement_id'];`
  (no `staff_name`/`staff_email`/`department`.)
- `isCertified(string $tt, string $tid, string $staffId, ?string $brand = null): bool` — true iff the
  staff has at least one **current** certification (status `current`, not soft-deleted; optional brand
  filter). Runs inside the tenant RLS frame (models use `BelongsToTenant`).
- `certificationsFor(string $tt, string $tid, string $staffId): array` — SAFE_FIELDS list of the
  staff's non-deleted certifications.

**C2.** Bind as a singleton in `OemCertServiceProvider::register()`
(`app()->singleton(OemCertDirectory::class)`), so siblings resolve it by class import + `app()`
(the sanctioned seam pattern). No new HTTP route, no new permission — consumers call it within their
own authz context, exactly as oem-cert consumes `StaffDirectory`/`VaultDirectory`.

---

## Firewall (this pass)

**Zero edits to `vctrbase-php` core.** All work is inside the plugin repo. Core/host seams
(`EntityReferenceService`, `VaultDirectory`, `StaffDirectory`, `TenantContext`) are consumed, never
modified. The plugin's throwaway test worktree must sit on core `dda744c`+ (which ships
`EntityReferenceService` + the in-host `VaultDirectory`/`StaffDirectory`) so the seams resolve — a
checkout requirement, not a core edit. A pass audit (`git -C ../../vctrbase-php status --porcelain`
empty after each task) confirms no file under the `vctrbase-php` tree is written.

## Deferred to explicit touchpoints (flagged, NOT this pass)

1. **Expiry-scheduler adoption** — needs the core scheduler to grow escalation (multi-assignee) +
   status-write-back hooks first (a core touchpoint). Until then the plugin keeps its own expiry job.
2. **Training→cert loop** — auto-create/renew a certification when the training module named by a
   requirement completes (via staff-hub `recordTrainingCompletion` + an inbound listener). Cross-plugin,
   heavier. **Parked for post-phase review** — weigh against the other deferred touchpoints once all
   phased Expand work is done, to decide which deferred items are worth building.
3. **Staff "Replace" / live email resolve** — needs a `StaffDirectory` PII seam (email) mirroring
   `CustomerDirectory::$includePii` — a staff-hub-side change.
4. **Real `date` columns + OEM/ASE CSV import + requirement-driven autofill** — the data-entry track;
   its own pass.
5. **Promote `certifies`/`evidence` fully into core `EntityRelation` usage** — once a reader plugin
   consumes the canonical strings.
6. **`cert → requirement 'fulfilled_by' training` edge** — pairs with the training loop.

## Testing

Run via `scripts/test-in-app.sh [path]` (mounts a throwaway `vctrbase-php` worktree on core
`dda744c`+, private DB, syncs `tests/` into `tests/Feature/Plugins/VbOemCert/`; harness helpers in
`tests/oc_bootstrap.php`).

- **OemCertRelation:** consts hold the expected string values.
- **Vault evidence:** the picker route returns `eligibleDocuments` (and an empty list when vault
  unavailable); a manage-tier update with a `vaultDocumentId` writes the `evidence` edge (and
  re-points/unlinks on change/clear); the `overview`/`staff` reads attach the resolved
  `{title, document_class, current_version}` evidence object for linked certs and omit it otherwise.
- **Staff edge:** a `store` with `staff_id` writes the `certifies` edge; an `update` that changes
  `staff_id` re-points it; no edge when `staff_id` absent.
- **OemCertDirectory:** `isCertified` true only for a current cert (false for expired/soft-deleted),
  brand filter honored; `certificationsFor` returns SAFE_FIELDS only (asserts no `staff_email`).
- **UI:** vitest covers the vault picker submission + evidence rendering; `npm run build` regenerates
  `dist/entry.js` (not committed).
- Full plugin Pest suite green at the end; `SignedInstallBootTest` + `SigningByteCompatTest` re-run
  after the manifest version bump.

## Execution

Opus SDD (house rule — implementer + reviewer both Opus 4.8). Owner holds the release button
(Touchpoint 5). No push/tag/publish without explicit go. Ships **v1.1.0** + CHANGELOG (Added).
