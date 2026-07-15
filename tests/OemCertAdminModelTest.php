<?php

use App\Audit\AuditableRegistry;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    // Install+boot so the ServiceProvider register() runs (AuditableRegistry
    // populated) and the tables + a bound TenantContext (for the AuditObserver)
    // are live for the model-behavior assertions.
    ocInstallForTest();
});

function makeStaffCert(array $overrides = []): StaffCertification
{
    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Test Staffer',
        'certification_name' => 'Test Cert',
        'brand' => 'Toyota',
        'status' => 'pending',
    ], $overrides));
}

function certActorId(): string
{
    return (string) Str::uuid();
}

it('is a PluginModel and an AdminManageableModel', function () {
    expect(new StaffCertification)->toBeInstanceOf(PluginModel::class)
        ->and(new StaffCertification)->toBeInstanceOf(AdminManageableModel::class);
});

it('registers the oem_cert_staff_certifications table for auditing', function () {
    expect(AuditableRegistry::hasTable('oem_cert_staff_certifications'))->toBeTrue();
});

it('applyAdminEdit updates fields, stamps editor, increments edit_count', function () {
    $actorId = certActorId();
    $cert = makeStaffCert();
    $cert->applyAdminEdit(['status' => 'current'], $actorId);
    $cert->refresh();
    expect($cert->status)->toBe('current')
        ->and($cert->edited_by_id)->toBe($actorId)
        ->and($cert->edit_count)->toBe(1)
        ->and($cert->edited_at)->not->toBeNull();
});

it('softDeleteWithReason then scopeActive hides it, restore brings it back', function () {
    $actorId = certActorId();
    $cert = makeStaffCert(['certification_name' => 'Delete Test']);
    $cert->softDeleteWithReason('test removal', $actorId);
    expect(StaffCertification::withoutTenantScope()->active()->whereKey($cert->id)->exists())->toBeFalse();
    $cert->refresh();
    expect($cert->deleted_by_id)->toBe($actorId)->and($cert->delete_reason)->toBe('test removal');
    $cert->restoreSoftDeleted();
    expect(StaffCertification::withoutTenantScope()->active()->whereKey($cert->id)->exists())->toBeTrue();
});
