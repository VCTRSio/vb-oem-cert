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

it('re-pointing evidence to the same vault document id does not create a duplicate edge', function () {
    $cert = vaultLinkCert();
    $doc = (string) Str::uuid();
    $actor = pluginTestUser('rooftop_owner');

    // Two PUTs with the SAME vaultDocumentId — link() must be idempotent on the core
    // unique 7-tuple, so the second call re-affirms rather than duplicating the edge.
    $this->actingAs($actor)->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => $doc])->assertOk();
    $this->actingAs($actor)->putJson("/api/v1/oem-cert/certifications/{$cert->id}", ['vaultDocumentId' => $doc])->assertOk();

    $edges = collect(ocEvidenceEdges($cert->id))->where('relation', OemCertRelation::EVIDENCE);
    expect($edges->count())->toBe(1)
        ->and($edges->pluck('target_id')->all())->toBe([$doc]);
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
    // vault_document_id is a uuid column, so the linked-doc id must be a valid uuid.
    $docId = (string) Str::uuid();
    $linked = vaultLinkCert(['vault_document_id' => $docId, 'certification_name' => 'Linked Cert']);
    $unlinked = vaultLinkCert(['certification_name' => 'Unlinked Cert']);

    ocBindFakeVault([
        $docId => ['id' => $docId, 'title' => 'Cert PDF', 'document_class' => 'certificate', 'current_version' => 1],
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
