# oem-cert Expand — Linking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn oem-cert's three inert/absent links into real tenant-scoped cross-plugin links — a `cert → staff.employee 'certifies'` edge, a `cert → vault.document 'evidence'` link (picker + edge + read enrichment + UI), and a new PII-free `OemCertDirectory` read seam — all zero-core.

**Architecture:** Consume the host seams `App\Support\EntityReferenceService` (core), `Vctrs\Plugins\Vault\VaultDirectory` (in-host, read-only), and the plugin's own model, by class import + `app()`. Add a plugin-local relation vocab class. Additive posture: the denormalized `staff_name`/`staff_email`/`department` cache stays; we only add ids/edges/reads. No `vctrbase-php` core edits.

**Tech Stack:** PHP 8 / Laravel plugin module (extracted, signed), Pest feature tests via `scripts/test-in-app.sh`, ESM UI (`ui/entry.tsx`, `R.createElement`, vendored `apiGet` kit) + vitest.

## Global Constraints

- **Core Change Firewall: ZERO edits to the `vctrbase-php` core tree.** All work inside the plugin repo. Audit: `git -C ../../vctrbase-php status --porcelain` empty after every task. (Docs/tests are firewall-exempt but still live in the plugin repo.)
- **Additive posture:** keep the existing `staff_name`/`staff_email`/`department` columns and the existing `StaffCertification::create([...])` and `update()` field maps. Only ADD ids/edges/reads. Removing the name cache is a deferred pass.
- **Relation vocab is plugin-local** — new `Vctrs\Plugins\VbOemCert\Support\OemCertRelation`; core `EntityReferenceService::link()` does NOT validate the relation string (expected).
- **`OemCertDirectory` is PII-free** — SAFE_FIELDS `id, brand, certification_name, status, expiry_date, requirement_id`; never `staff_name`/`staff_email`.
- **Vault linking is READ-only + links EXISTING docs** — `VaultDirectory` has no write seam; uploading the PDF stays vault's job. Guard vault availability (`class_exists` + `app()->bound`) so a host without vault degrades gracefully (mirrors the existing `staffDirectoryAvailable()`).
- Ships **v1.1.0** + CHANGELOG (Added). Opus SDD (implementer + reviewer). Owner holds release (Touchpoint 5) — no push/tag/publish without explicit go.
- Test worktree must sit on core `dda744c`+ (ships `EntityReferenceService` + in-host `VaultDirectory`/`StaffDirectory`) — a checkout requirement, not a core edit.

**Seam signatures (consumed; verify against source in the mounted worktree before trusting):**
- `App\Support\EntityReferenceService::link(string $tt, string $tid, string $sourceType, string $sourceId, string $targetType, string $targetId, string $relation, ?string $createdBy = null): string` (idempotent firstOrCreate). `::forSource($tt,$tid,$sourceType,$sourceId): list<array{target_type,target_id,relation}>`. `::unlink($tt,$tid,$sourceType,$sourceId,$targetType,$targetId,$relation): void`.
- `Vctrs\Plugins\Vault\VaultDirectory::eligibleDocuments(string $tt, string $tid, int $limit = 100): array` and `::lookup(string $tt, string $tid, string $id): ?array` — both return SAFE_FIELDS `[id, title, document_class, current_version]`.
- `App\Support\TenantContext` — `activeTenantType()`, `activeTenantId()`, `userId()` (empty string when no user).

---

### Task 1: `OemCertRelation` + staff `certifies` edge on store

**Files:**
- Create: `src/Support/OemCertRelation.php`
- Modify: `src/Http/Controllers/CertificationController.php` (`store`: wrap create+edge in a transaction; add the `certifies` edge; add imports)
- Test: `tests/OemCertLinkingStaffTest.php` (new)

**Interfaces:**
- Produces: `Vctrs\Plugins\VbOemCert\Support\OemCertRelation` with consts `CERTIFIES='certifies'`, `EVIDENCE='evidence'`, `CERT_SOURCE_TYPE='vb-oem-cert.certification'`, `STAFF_TARGET_TYPE='staff.employee'`, `VAULT_TARGET_TYPE='vault.document'`. Consumed by Task 2 (evidence edge) and Task 3 (source type).
- Produces: on `POST /certifications` with a `staffId`, a `cert → staff.employee 'certifies'` entity_reference edge.

- [ ] **Step 1: Write `OemCertRelation`**

Create `src/Support/OemCertRelation.php`:

```php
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
```

- [ ] **Step 2: Write the failing staff-edge test**

Create `tests/OemCertLinkingStaffTest.php`. Mirrors `tests/OemCertCertificationWriteTest.php` for install/acting-as. `pluginTestUser`, `PLUGIN_TEST_TENANT`, `ocInstallForTest` are provided by `oc_bootstrap.php` + the harness. The store envelope nests the id at `data.id` (confirm against `ApiResponse::success`; the write suite asserts `status` at the top level).

```php
<?php

use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Support\OemCertRelation;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
});

function ocStaffEdges(string $certId): array
{
    $ctx = app(TenantContext::class);

    return app(EntityReferenceService::class)->forSource(
        $ctx->activeTenantType(),
        $ctx->activeTenantId(),
        OemCertRelation::CERT_SOURCE_TYPE,
        $certId,
    );
}

it('writes a certifies edge from the cert to the staff employee on store', function () {
    $staffId = (string) Str::uuid();

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/oem-cert/certifications', [
            'staffId' => $staffId,
            'staffName' => 'Cert Holder',
            'brand' => 'Toyota',
            'certificationName' => 'EV Certified',
        ])->assertOk();

    $certId = $res->json('data.id');

    expect(collect(ocStaffEdges($certId))->contains(fn (array $e) => $e['relation'] === OemCertRelation::CERTIFIES
        && $e['target_type'] === OemCertRelation::STAFF_TARGET_TYPE
        && $e['target_id'] === $staffId))->toBeTrue();
});

it('writes no edge when a cert is stored without a staff_id', function () {
    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/oem-cert/certifications', [
            'staffName' => 'Walk-in Only',
            'brand' => 'Ford',
            'certificationName' => 'Basic',
        ])->assertOk();

    expect(ocStaffEdges($res->json('data.id')))->toBe([]);
});
```

- [ ] **Step 3: Run it — expect FAIL** (no edge written yet)

Run: `bash scripts/test-in-app.sh tests/OemCertLinkingStaffTest.php`
Expected: FAIL (first test: edge not found).

- [ ] **Step 4: Add the edge in `CertificationController::store`**

In `src/Http/Controllers/CertificationController.php`, add imports near the top (after the existing `use` lines):

```php
use App\Support\EntityReferenceService;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbOemCert\Support\OemCertRelation;
```

Replace the body of `store()` so the create + edge run in one transaction (the `StaffCertification::create([...])` array is UNCHANGED; the feed event stays after, best-effort as today):

```php
public function store(StoreCertificationRequest $request): JsonResponse
{
    $cert = DB::transaction(function () use ($request) {
        $cert = StaffCertification::create([
            'staff_id' => $request->input('staffId'),
            'staff_name' => $request->input('staffName'),
            'staff_email' => $request->input('staffEmail'),
            'department' => $request->input('department'),
            'brand' => $request->input('brand'),
            'certification_name' => $request->input('certificationName'),
            'requirement_id' => $request->input('requirementId'),
            'issued_date' => $request->input('issuedDate'),
            'expiry_date' => $request->input('expiryDate'),
            'score' => $request->input('score'),
            'notes' => $request->input('notes'),
            'status' => 'pending',
        ]);

        $staffId = $cert->staff_id;
        if ($staffId !== null && $staffId !== '') {
            $ctx = app(TenantContext::class);
            app(EntityReferenceService::class)->link(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                OemCertRelation::CERT_SOURCE_TYPE,
                (string) $cert->id,
                OemCertRelation::STAFF_TARGET_TYPE,
                (string) $staffId,
                OemCertRelation::CERTIFIES,
                $ctx->userId() !== '' ? $ctx->userId() : null,
            );
        }

        return $cert;
    });

    try {
        event(new FeedEventRequested(
            tenantType: $cert->tenant_type, tenantId: $cert->tenant_id,
            actorType: 'user', actorId: app(TenantContext::class)->userId(),
            sourceType: 'vb-oem-cert', sourceId: (string) $cert->id,
            pluginNamespace: 'vb-oem-cert', eventType: 'oem_cert.issued',
            summary: "Certification issued: {$cert->certification_name} — {$cert->staff_name}",
        ));
    } catch (\Throwable $e) {
        report($e);
    }

    return ApiResponse::success(['id' => $cert->id]);
}
```

- [ ] **Step 5: Run it — expect PASS**

Run: `bash scripts/test-in-app.sh tests/OemCertLinkingStaffTest.php`
Expected: PASS (both cases).

- [ ] **Step 6: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add src/Support/OemCertRelation.php src/Http/Controllers/CertificationController.php tests/OemCertLinkingStaffTest.php
git commit -m "feat(linking): OemCertRelation + cert->staff.employee certifies edge on store (Expand T1)"
```

---

### Task 2: Vault evidence — picker route + edge on update + read enrichment

**Files:**
- Modify: `src/Http/Controllers/CertificationController.php` (add `vaultDirectoryAvailable()`, `vaultDocuments()`, `resolveEvidence()`; reconcile the evidence edge in `update()`; attach `evidence` in `overview()` + `staff()`)
- Modify: `src/routes.php` (add the `GET /vault-documents` route)
- Test: `tests/OemCertLinkingVaultTest.php` (new)

**Interfaces:**
- Consumes: `OemCertRelation` (Task 1), `EntityReferenceService`, `Vctrs\Plugins\Vault\VaultDirectory`.
- Produces: `GET /api/v1/oem-cert/vault-documents` → `{documents: [{id,title,document_class,current_version}]}` (empty when vault unavailable). A manage-tier update carrying `vaultDocumentId` writes/re-points/unlinks a `cert → vault.document 'evidence'` edge. `overview()` main list rows and `staff()` rows carry an `evidence` key: the resolved `{id,title,document_class,current_version}` object, or `null`.

- [ ] **Step 1: Write the failing vault test**

Create `tests/OemCertLinkingVaultTest.php`. Binds a fake `VaultDirectory` (anonymous subclass) so the tests don't depend on the vault plugin's schema. Seeds certs directly via the model.

```php
<?php

use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Str;
use Vctrs\Plugins\Vault\VaultDirectory;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;
use Vctrs\Plugins\VbOemCert\Support\OemCertRelation;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
});

function vaultLinkCert(array $overrides = []): StaffCertification
{
    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Vault Test',
        'certification_name' => 'Cert With Evidence',
        'brand' => 'Toyota',
        'status' => 'current',
    ], $overrides));
}

/** Bind a fake VaultDirectory returning the given docs keyed by id. */
function ocBindFakeVault(array $docsById): void
{
    app()->instance(VaultDirectory::class, new class($docsById) extends VaultDirectory
    {
        /** @param array<string, array<string, mixed>> $docsById */
        public function __construct(private array $docsById) {}

        public function eligibleDocuments(string $tenantType, string $tenantId, int $limit = 100): array
        {
            return array_values($this->docsById);
        }

        public function lookup(string $tenantType, string $tenantId, string $id): ?array
        {
            return $this->docsById[$id] ?? null;
        }
    });
}

function ocEvidenceEdges(string $certId): array
{
    $ctx = app(TenantContext::class);

    return app(EntityReferenceService::class)->forSource(
        $ctx->activeTenantType(), $ctx->activeTenantId(),
        OemCertRelation::CERT_SOURCE_TYPE, $certId,
    );
}

it('vault-documents picker returns eligible documents when vault is available', function () {
    ocBindFakeVault([
        'doc-1' => ['id' => 'doc-1', 'title' => 'ASE Master', 'document_class' => 'certificate', 'current_version' => 2],
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/oem-cert/vault-documents')
        ->assertOk()
        ->assertJsonPath('data.documents.0.id', 'doc-1')
        ->assertJsonPath('data.documents.0.title', 'ASE Master');
});

it('vault-documents picker degrades to an empty list when vault is unavailable', function () {
    app()->forgetInstance(VaultDirectory::class);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/oem-cert/vault-documents')
        ->assertOk()
        ->assertJsonPath('data.documents', []);
});

it('writes an evidence edge when a cert is updated with a vaultDocumentId', function () {
    $cert = vaultLinkCert();
    $doc = (string) Str::uuid();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => $doc])
        ->assertOk();

    expect(collect(ocEvidenceEdges($cert->id))->contains(fn (array $e) => $e['relation'] === OemCertRelation::EVIDENCE
        && $e['target_type'] === OemCertRelation::VAULT_TARGET_TYPE
        && $e['target_id'] === $doc))->toBeTrue();
});

it('re-points the evidence edge when the vaultDocumentId changes', function () {
    $cert = vaultLinkCert();
    $doc1 = (string) Str::uuid();
    $doc2 = (string) Str::uuid();
    $actor = pluginTestUser('rooftop_owner');

    $this->actingAs($actor)->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => $doc1])->assertOk();
    $this->actingAs($actor)->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => $doc2])->assertOk();

    $edges = collect(ocEvidenceEdges($cert->id))->where('relation', OemCertRelation::EVIDENCE);
    expect($edges->pluck('target_id')->all())->toBe([$doc2]);
});

it('unlinks the evidence edge when the vaultDocumentId is cleared to null', function () {
    $cert = vaultLinkCert();
    $doc = (string) Str::uuid();
    $actor = pluginTestUser('rooftop_owner');

    $this->actingAs($actor)->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => $doc])->assertOk();
    $this->actingAs($actor)->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => null])->assertOk();

    expect(collect(ocEvidenceEdges($cert->id))->where('relation', OemCertRelation::EVIDENCE)->all())->toBe([]);
});

it('overview attaches the resolved evidence object for a linked cert and null otherwise', function () {
    $linked = vaultLinkCert(['vault_document_id' => 'doc-9', 'certification_name' => 'Linked Cert']);
    $unlinked = vaultLinkCert(['certification_name' => 'Unlinked Cert']);

    ocBindFakeVault([
        'doc-9' => ['id' => 'doc-9', 'title' => 'Cert PDF', 'document_class' => 'certificate', 'current_version' => 1],
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/oem-cert/overview')
        ->assertOk();

    $rows = collect($res->json('data.certifications'));
    $linkedRow = $rows->firstWhere('id', $linked->id);
    $unlinkedRow = $rows->firstWhere('id', $unlinked->id);

    expect($linkedRow['evidence']['title'])->toBe('Cert PDF')
        ->and($linkedRow['evidence']['current_version'])->toBe(1)
        ->and($unlinkedRow['evidence'])->toBeNull();
});
```

Note on the "degrades" test: it assumes vault is NOT bound by default in the harness (only oem-cert is installed/booted). `forgetInstance` clears any instance the fake bound earlier. If the harness turns out to bind `VaultDirectory` by default, this assertion instead proves the fake path — adjust the expectation to match the real guard contract (available → list, unavailable → empty) rather than deleting the case.

- [ ] **Step 2: Run it — expect FAIL**

Run: `bash scripts/test-in-app.sh tests/OemCertLinkingVaultTest.php`
Expected: FAIL (route 404 / no edge / no `evidence` key).

- [ ] **Step 3: Add the vault route**

In `src/routes.php`, add under the `// ── Reads ──` block (after the `assignable-staff` route), gated on the manage tier (the picker feeds the edit form):

```php
        Route::get('/vault-documents', [CertificationController::class, 'vaultDocuments'])
            ->middleware('can:oem_cert.manage.rooftop')->name('vault-documents');
```

- [ ] **Step 4: Add the vault controller methods + edge reconcile + enrichment**

In `src/Http/Controllers/CertificationController.php`:

(a) Add the import (Task 1 already added `EntityReferenceService`, `DB`, `OemCertRelation`):

```php
use Vctrs\Plugins\Vault\VaultDirectory;
```

(b) Add the availability guard + picker action + evidence resolver (place near `staffDirectoryAvailable()`):

```php
    /**
     * Whether the shared vault directory contract is resolvable in this host.
     * Mirrors staffDirectoryAvailable(): a host without vault degrades to an
     * empty picker / no enrichment instead of a container-resolution fatal.
     */
    private function vaultDirectoryAvailable(): bool
    {
        return class_exists(VaultDirectory::class) && app()->bound(VaultDirectory::class);
    }

    /**
     * PII-free picker of vault documents eligible to be linked as a certificate's
     * evidence. Reads the shared vault directory (SAFE_FIELDS only), tenant-scoped.
     */
    public function vaultDocuments(Request $request): JsonResponse
    {
        if (! $this->vaultDirectoryAvailable()) {
            return ApiResponse::success(['documents' => []]);
        }

        $ctx = app(TenantContext::class);

        $documents = app(VaultDirectory::class)->eligibleDocuments(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            (int) $request->query('limit', 100),
        );

        return ApiResponse::success(['documents' => $documents]);
    }

    /**
     * Resolve the linked vault document summary for a cert, or null when there is
     * no link or vault is unavailable. SAFE_FIELDS only (id/title/document_class/current_version).
     *
     * @return array<string, mixed>|null
     */
    private function resolveEvidence(?string $vaultDocumentId, TenantContext $ctx): ?array
    {
        if ($vaultDocumentId === null || $vaultDocumentId === '' || ! $this->vaultDirectoryAvailable()) {
            return null;
        }

        return app(VaultDirectory::class)->lookup(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $vaultDocumentId,
        );
    }
```

(c) Reconcile the evidence edge in `update()`. Capture the previous id before applying, then wrap the apply + reconcile in a transaction. The existing `$map`/`$updates` loop and the status logic are UNCHANGED — only the persistence is moved into the transaction and the edge reconcile is added:

```php
    public function update(UpdateCertificationRequest $request, string $id): JsonResponse
    {
        $cert = StaffCertification::query()->findOrFail($id);
        $previousVaultDocumentId = $cert->vault_document_id;

        /** @var array<string, string> $map */
        $map = [
            'issuedDate' => 'issued_date',
            'expiryDate' => 'expiry_date',
            'score' => 'score',
            'vaultDocumentId' => 'vault_document_id',
            'notes' => 'notes',
        ];

        $updates = [];
        foreach ($map as $input => $column) {
            if ($request->has($input)) {
                $updates[$column] = $request->input($input);
            }
        }

        if ($request->has('expiryDate')) {
            $updates['status'] = $this->computeCertStatus($request->input('expiryDate'));
        } elseif ($request->has('status')) {
            $updates['status'] = $request->input('status');
        }

        $cert = DB::transaction(function () use ($cert, $updates, $request, $previousVaultDocumentId) {
            $cert->update($updates);

            if ($request->has('vaultDocumentId')) {
                $ctx = app(TenantContext::class);
                $refs = app(EntityReferenceService::class);
                $newId = $cert->vault_document_id;

                if ($previousVaultDocumentId !== null && $previousVaultDocumentId !== $newId) {
                    $refs->unlink(
                        $ctx->activeTenantType(), $ctx->activeTenantId(),
                        OemCertRelation::CERT_SOURCE_TYPE, (string) $cert->id,
                        OemCertRelation::VAULT_TARGET_TYPE, (string) $previousVaultDocumentId,
                        OemCertRelation::EVIDENCE,
                    );
                }

                if ($newId !== null && $newId !== '') {
                    $refs->link(
                        $ctx->activeTenantType(), $ctx->activeTenantId(),
                        OemCertRelation::CERT_SOURCE_TYPE, (string) $cert->id,
                        OemCertRelation::VAULT_TARGET_TYPE, (string) $newId,
                        OemCertRelation::EVIDENCE,
                        $ctx->userId() !== '' ? $ctx->userId() : null,
                    );
                }
            }

            return $cert;
        });

        return ApiResponse::success(['id' => $cert->id]);
    }
```

(d) Attach `evidence` in the read paths. In `overview()`, capture the context and add the key to the MAIN certifications map (`$withStatus`). At the top of `overview()`:

```php
        $ctx = app(TenantContext::class);
```

Then in the `$withStatus = $certifications->map(...)` closure, add one line to the returned array (keep every existing key):

```php
            'evidence' => $this->resolveEvidence($cert->vault_document_id, $ctx),
```

(The `upcomingExpirations` map is unchanged — no evidence there.)

In `staff()`, at the top capture the context:

```php
        $ctx = app(TenantContext::class);
```

and add the same line to the `$rows = $certifications->map(...)` closure's returned array:

```php
            'evidence' => $this->resolveEvidence($cert->vault_document_id, $ctx),
```

- [ ] **Step 5: Run it — expect PASS**

Run: `bash scripts/test-in-app.sh tests/OemCertLinkingVaultTest.php`
then the existing write suite for regression: `bash scripts/test-in-app.sh tests/OemCertCertificationWriteTest.php`
Expected: both PASS.

- [ ] **Step 6: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add src/Http/Controllers/CertificationController.php src/routes.php tests/OemCertLinkingVaultTest.php
git commit -m "feat(linking): vault evidence — picker route + cert->vault evidence edge + read enrichment (Expand T2)"
```

---

### Task 3: `OemCertDirectory` read seam

**Files:**
- Create: `src/OemCertDirectory.php`
- Modify: `src/OemCertServiceProvider.php` (bind the singleton in `register()`)
- Test: `tests/OemCertDirectoryTest.php` (new)

**Interfaces:**
- Produces: `Vctrs\Plugins\VbOemCert\OemCertDirectory` bound as a singleton — `isCertified(string $tt, string $tid, string $staffId, ?string $brand = null): bool` and `certificationsFor(string $tt, string $tid, string $staffId): array` (SAFE_FIELDS `id, brand, certification_name, status, expiry_date, requirement_id`, PII-free).

- [ ] **Step 1: Write the failing directory test**

Create `tests/OemCertDirectoryTest.php`:

```php
<?php

use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;
use Vctrs\Plugins\VbOemCert\OemCertDirectory;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
});

function ocDirCert(array $overrides = []): StaffCertification
{
    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_id' => (string) Str::uuid(),
        'staff_name' => 'Dir Test',
        'staff_email' => 'dir@example.com',
        'certification_name' => 'Toyota EV',
        'brand' => 'Toyota',
        'status' => 'current',
    ], $overrides));
}

it('isCertified is true for a current cert and honors the brand filter', function () {
    $staff = (string) Str::uuid();
    ocDirCert(['staff_id' => $staff, 'brand' => 'Toyota', 'status' => 'current']);

    $dir = app(OemCertDirectory::class);
    expect($dir->isCertified('rooftop', PLUGIN_TEST_TENANT, $staff))->toBeTrue()
        ->and($dir->isCertified('rooftop', PLUGIN_TEST_TENANT, $staff, 'Toyota'))->toBeTrue()
        ->and($dir->isCertified('rooftop', PLUGIN_TEST_TENANT, $staff, 'Ford'))->toBeFalse();
});

it('isCertified is false for expired or soft-deleted certs', function () {
    $expiredStaff = (string) Str::uuid();
    ocDirCert(['staff_id' => $expiredStaff, 'status' => 'expired']);

    $deletedStaff = (string) Str::uuid();
    $deleted = ocDirCert(['staff_id' => $deletedStaff, 'status' => 'current']);
    // Soft-delete via the model's own lifecycle method (same call the destroy endpoint uses).
    $deleted->softDeleteWithReason(null, (string) Str::uuid());

    $dir = app(OemCertDirectory::class);
    expect($dir->isCertified('rooftop', PLUGIN_TEST_TENANT, $expiredStaff))->toBeFalse()
        ->and($dir->isCertified('rooftop', PLUGIN_TEST_TENANT, $deletedStaff))->toBeFalse();
});

it('certificationsFor returns SAFE_FIELDS only — no staff PII', function () {
    $staff = (string) Str::uuid();
    ocDirCert(['staff_id' => $staff, 'brand' => 'Toyota', 'status' => 'current']);

    $rows = app(OemCertDirectory::class)->certificationsFor('rooftop', PLUGIN_TEST_TENANT, $staff);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toHaveKeys(['id', 'brand', 'certification_name', 'status', 'expiry_date', 'requirement_id'])
        ->and($rows[0])->not->toHaveKey('staff_email')
        ->and($rows[0])->not->toHaveKey('staff_name');
});
```

- [ ] **Step 2: Run it — expect FAIL** (class missing / unbound)

Run: `bash scripts/test-in-app.sh tests/OemCertDirectoryTest.php`
Expected: FAIL.

- [ ] **Step 3: Write `OemCertDirectory`**

Create `src/OemCertDirectory.php`. Scopes explicitly to the passed tenant via `withoutTenantScope()` + a tenant filter (the sanctioned read-seam pattern — correct regardless of ambient context); `active()` excludes soft-deleted:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert;

use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

/**
 * Sanctioned cross-plugin read seam for oem-cert. Lets sibling plugins treat
 * certification as a linkable fact without importing the model. Array-returning,
 * explicitly tenant-scoped, PII-free (no staff name/email). Mirrors the
 * StaffDirectory / InventoryDirectory conventions.
 */
class OemCertDirectory
{
    /** PII-free projection returned by certificationsFor(). */
    public const SAFE_FIELDS = ['id', 'brand', 'certification_name', 'status', 'expiry_date', 'requirement_id'];

    /**
     * Whether the staff member holds at least one current (non-expired,
     * non-deleted) certification, optionally filtered to a brand.
     */
    public function isCertified(string $tenantType, string $tenantId, string $staffId, ?string $brand = null): bool
    {
        return StaffCertification::withoutTenantScope()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->active()
            ->where('staff_id', $staffId)
            ->where('status', 'current')
            ->when($brand !== null, fn ($q) => $q->where('brand', $brand))
            ->exists();
    }

    /**
     * PII-free list of the staff member's non-deleted certifications.
     *
     * @return list<array<string, mixed>>
     */
    public function certificationsFor(string $tenantType, string $tenantId, string $staffId): array
    {
        return StaffCertification::withoutTenantScope()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->active()
            ->where('staff_id', $staffId)
            ->orderBy('brand')
            ->get()
            ->map(fn (StaffCertification $c) => $c->only(self::SAFE_FIELDS))
            ->all();
    }
}
```

- [ ] **Step 4: Bind the singleton in the ServiceProvider**

In `src/OemCertServiceProvider.php`, in `register()` (after the existing `AuditableRegistry::register(...)` lines, before/after the `Route::group`), add:

```php
        app()->singleton(OemCertDirectory::class);
```

(`OemCertDirectory` is in the same namespace `Vctrs\Plugins\VbOemCert` as the provider — no import needed.)

- [ ] **Step 5: Run it — expect PASS**

Run: `bash scripts/test-in-app.sh tests/OemCertDirectoryTest.php`
Expected: PASS (all three cases).

- [ ] **Step 6: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add src/OemCertDirectory.php src/OemCertServiceProvider.php tests/OemCertDirectoryTest.php
git commit -m "feat(linking): OemCertDirectory PII-free read seam (isCertified / certificationsFor) (Expand T3)"
```

---

### Task 4: UI — vault picker + evidence display

**Files:**
- Modify: `ui/entry.tsx` (certification manage/detail surface: vault picker + evidence affordance)
- Modify: `ui/__tests__/entry.test.tsx`
- Build: regenerate `dist/entry.js` via `npm run build` (gitignored — NOT committed)

**Interfaces:**
- Consumes: `GET /api/v1/oem-cert/vault-documents` → `{documents:[{id,title,document_class,current_version}]}`; the cert rows from `/overview` + `/staff/{id}` now carry an `evidence` object (`{id,title,document_class,current_version}` or `null`); the existing update `PUT /certifications/{id}` accepts `vaultDocumentId`.

- [ ] **Step 1: Inspect the current UI + test idiom**

Re-read `ui/entry.tsx` (658 lines — the certification manage form and the row/detail rendering) and `ui/__tests__/entry.test.tsx` (the host-injection + `apiGet`/axios-mock pattern). Match the file's `R.createElement` idiom and its `apiGet`/`createApiClient` usage exactly — no JSX, no new dependencies. Note where the update PUT is issued and where a cert row/detail is rendered.

- [ ] **Step 2: Add failing vitest cases**

In `ui/__tests__/entry.test.tsx`, mirror the existing mock style. Add: (a) choosing a document from the vault picker submits `vaultDocumentId` in the `PUT /certifications/{id}` body; (b) a cert whose `evidence` object is present renders the certificate affordance (its `title`); (c) a cert with `evidence: null` renders no affordance. Use the existing axios/apiGet mock to stub `/vault-documents` returning `{documents:[{id:'doc-1',title:'ASE Master',document_class:'certificate',current_version:2}]}`.

- [ ] **Step 3: Run vitest — expect FAIL**

Run: `npm test`
Expected: FAIL.

- [ ] **Step 4: Implement the picker + evidence affordance**

In `ui/entry.tsx`, in the certification manage form and the row/detail rendering — mirror the file's existing components (`TextInput`, `Button`, the `apiGet` query hook). Illustrative shape (adapt to the real component structure):

```js
// A search-select over vault documents, mirroring the file's existing input idiom.
// On select it sets the local `vaultDocumentId` used by the existing update PUT.
const [vaultDocs, setVaultDocs] = R.useState([]);
R.useEffect(() => {
  apiGet('/api/v1/oem-cert/vault-documents', api)
    .then((d) => setVaultDocs(Array.isArray(d?.documents) ? d.documents : []))
    .catch(() => setVaultDocs([]));
}, []);
// ...render an option list of `${doc.title} (v${doc.current_version})`; onSelect → setForm(f => ({...f, vaultDocumentId: doc.id }))
// Include `vaultDocumentId` in the PUT payload only when set.

// Evidence affordance on a cert row/detail, from the enriched `evidence` object:
cert.evidence
  ? R.createElement('span', { style: { fontSize: 12, opacity: 0.8 } },
      `Certificate: ${cert.evidence.title} (v${cert.evidence.current_version})`)
  : null
```

- [ ] **Step 5: Run vitest — expect PASS**

Run: `npm test`
Expected: PASS.

- [ ] **Step 6: Build the bundle (do NOT commit dist)**

Run: `npm run build`
Expected: `dist/entry.js` regenerated, no errors. Confirm `git status` does not stage anything under `dist/` (it is gitignored; the release zip rebuilds it).

- [ ] **Step 7: Firewall check + commit**

```bash
git -C ../../vctrbase-php status --porcelain   # expect empty
git add ui/entry.tsx ui/__tests__/entry.test.tsx
git commit -m "feat(ui): vault-document picker + certificate evidence affordance on certifications (Expand T4)"
```

---

## Final gate (after all tasks)

- [ ] Whole plugin suite: `bash scripts/test-in-app.sh` → all green.
- [ ] `npm test` green; `npm run build` clean.
- [ ] Firewall audit: `git -C ../../vctrbase-php status --porcelain` empty (zero core edits).
- [ ] Bump `manifest.json` version `1.0.0` → **1.1.0**; add a CHANGELOG `## [1.1.0]` **Added** entry (staff `certifies` edge; vault `evidence` linking — picker + edge + read enrichment + UI affordance; `OemCertDirectory` read seam). Note: expiry adoption is intentionally NOT part of this release (deferred).
- [ ] Re-run `tests/SignedInstallBootTest.php` + `tests/SigningByteCompatTest.php` after the manifest bump (`bash scripts/test-in-app.sh tests/SignedInstallBootTest.php` etc.).
- [ ] Whole-branch review (Opus). Owner Touchpoint 5 for release — NO push/tag/publish without go.

## Deferred (flagged, NOT this pass — see spec)

1. Expiry-scheduler adoption (needs core scheduler escalation + status-write-back hooks — a core touchpoint).
2. Training→cert loop (staff-hub `recordTrainingCompletion` + inbound listener) — **parked for post-phase review** against the other deferred touchpoints.
3. Staff "Replace" / live email resolve (needs a `StaffDirectory` email PII seam — staff-hub change).
4. Real `date` columns + OEM/ASE CSV import + requirement-driven autofill (data-entry track).
5. Admin-tier `staff_id` change re-pointing the `certifies` edge (manage-tier store is the only edge write this pass; `staff_id` is not mutable via the manage update map).
