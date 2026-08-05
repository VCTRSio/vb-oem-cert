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
