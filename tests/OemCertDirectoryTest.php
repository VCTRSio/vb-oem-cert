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

    // Bind to the constant and assert the FULL SAFE_FIELDS set is present and that the
    // row carries EXACTLY those keys (count match) — so no PII column can slip through —
    // plus explicit negative assertions for each PII field.
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toHaveKeys(OemCertDirectory::SAFE_FIELDS)
        ->and(array_keys($rows[0]))->toHaveCount(count(OemCertDirectory::SAFE_FIELDS))
        ->and($rows[0])->not->toHaveKey('staff_email')
        ->and($rows[0])->not->toHaveKey('staff_name')
        ->and($rows[0])->not->toHaveKey('department')
        ->and($rows[0])->not->toHaveKey('notes');
});
