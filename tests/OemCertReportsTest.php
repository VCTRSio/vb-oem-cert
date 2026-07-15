<?php

use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\Requirement;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

function oemCertReport(array $overrides = []): StaffCertification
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

function oemReq(array $overrides = []): Requirement
{
    return Requirement::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'brand' => 'Toyota',
        'certification_name' => 'Req Cert',
        'renewal_frequency_months' => 12,
        'is_active' => true,
    ], $overrides));
}

beforeEach(function () {
    ocInstallForTest();
});

// -----------------------------------------------------------------------
// getOverview: upcomingExpirations projection (GET /overview)
// -----------------------------------------------------------------------

it('adds upcomingExpirations to the overview: only non-expired (stored), expiry-dated, <=90 day certs', function () {
    $u = pluginTestUser();

    oemCertReport(['expiry_date' => now()->addDays(10)->format('Y-m-d'), 'staff_name' => 'Soon A', 'status' => 'pending']);
    oemCertReport(['expiry_date' => now()->addDays(80)->format('Y-m-d'), 'staff_name' => 'Soon B', 'status' => 'current']);
    oemCertReport(['expiry_date' => now()->addDays(200)->format('Y-m-d'), 'staff_name' => 'Far', 'status' => 'current']);
    oemCertReport(['expiry_date' => now()->subDays(5)->format('Y-m-d'), 'staff_name' => 'Gone', 'status' => 'expired']);
    oemCertReport(['expiry_date' => null, 'staff_name' => 'NoDate', 'status' => 'pending']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/overview')
        ->assertOk()
        ->assertJsonCount(2, 'data.upcomingExpirations')
        ->assertJsonPath('data.upcomingExpirations.0.staff_name', 'Soon A')
        ->assertJsonPath('data.upcomingExpirations.1.staff_name', 'Soon B')
        // Emitted status is the STORED column, NOT computedStatus().
        ->assertJsonPath('data.upcomingExpirations.0.status', 'pending')
        ->assertJsonPath('data.upcomingExpirations.1.status', 'current')
        ->assertJsonPath('data.upcomingExpirations.0.brand', 'Toyota');
});

it('caps upcomingExpirations at 20 non-expired rows even when many expired certs exist', function () {
    $u = pluginTestUser();

    for ($i = 1; $i <= 22; $i++) {
        oemCertReport([
            'expiry_date' => now()->addDays($i)->format('Y-m-d'),
            'staff_name' => sprintf('Live %02d', $i),
            'status' => 'current',
        ]);
    }

    foreach ([-30, -20, -10, -5, -1] as $offset) {
        oemCertReport([
            'expiry_date' => now()->addDays($offset)->format('Y-m-d'),
            'staff_name' => 'Expired '.abs($offset),
            'status' => 'expired',
        ]);
    }

    $this->actingAs($u)->getJson('/api/v1/oem-cert/overview')
        ->assertOk()
        ->assertJsonCount(20, 'data.upcomingExpirations')
        ->assertJsonPath('data.upcomingExpirations.0.staff_name', 'Live 01')
        ->assertJsonPath('data.upcomingExpirations.0.status', 'current')
        ->assertJsonPath('data.upcomingExpirations.19.staff_name', 'Live 20')
        ->assertJsonPath('data.upcomingExpirations.19.status', 'current');
});

it('orders upcomingExpirations by expiry_date ascending', function () {
    $u = pluginTestUser();

    oemCertReport(['expiry_date' => now()->addDays(60)->format('Y-m-d'), 'staff_name' => 'Third']);
    oemCertReport(['expiry_date' => now()->addDays(5)->format('Y-m-d'), 'staff_name' => 'First']);
    oemCertReport(['expiry_date' => now()->addDays(30)->format('Y-m-d'), 'staff_name' => 'Second']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/overview')
        ->assertOk()
        ->assertJsonCount(3, 'data.upcomingExpirations')
        ->assertJsonPath('data.upcomingExpirations.0.staff_name', 'First')
        ->assertJsonPath('data.upcomingExpirations.1.staff_name', 'Second')
        ->assertJsonPath('data.upcomingExpirations.2.staff_name', 'Third');
});

it('excludes soft-deleted certs from upcomingExpirations', function () {
    $u = pluginTestUser();

    $deleted = oemCertReport(['expiry_date' => now()->addDays(10)->format('Y-m-d'), 'staff_name' => 'Deleted']);
    $deleted->update(['deleted_at' => now()]);
    oemCertReport(['expiry_date' => now()->addDays(20)->format('Y-m-d'), 'staff_name' => 'Kept']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/overview')
        ->assertOk()
        ->assertJsonCount(1, 'data.upcomingExpirations')
        ->assertJsonPath('data.upcomingExpirations.0.staff_name', 'Kept');
});

// -----------------------------------------------------------------------
// getComplianceReport: JSON projection (GET /compliance-report)
// -----------------------------------------------------------------------

it('builds the compliance report grouped by brand with stored-status counts and percent', function () {
    $u = pluginTestUser('rooftop_owner');

    oemReq(['brand' => 'Toyota', 'certification_name' => 'T-Req-1']);
    oemReq(['brand' => 'Toyota', 'certification_name' => 'T-Req-2']);
    oemReq(['brand' => 'Toyota', 'certification_name' => 'T-Req-3']);
    oemCertReport(['brand' => 'Toyota', 'status' => 'current', 'expiry_date' => now()->addDays(400)->format('Y-m-d')]);
    oemCertReport(['brand' => 'Toyota', 'status' => 'current', 'expiry_date' => now()->addDays(300)->format('Y-m-d')]);
    oemCertReport(['brand' => 'Toyota', 'status' => 'expiring_soon']);
    oemCertReport(['brand' => 'Toyota', 'status' => 'expired']);
    oemCertReport(['brand' => 'Honda', 'status' => 'pending']);

    $res = $this->actingAs($u)->getJson('/api/v1/oem-cert/compliance-report')->assertOk();

    $res->assertJsonPath('data.reports.0.brand', 'Honda')
        ->assertJsonPath('data.reports.0.totalRequired', 0)
        ->assertJsonPath('data.reports.0.pending', 1)
        ->assertJsonPath('data.reports.0.compliancePercent', 0)
        ->assertJsonPath('data.reports.1.brand', 'Toyota')
        ->assertJsonPath('data.reports.1.totalRequired', 3)
        ->assertJsonPath('data.reports.1.current', 2)
        ->assertJsonPath('data.reports.1.expiringSoon', 1)
        ->assertJsonPath('data.reports.1.expired', 1)
        ->assertJsonPath('data.reports.1.pending', 0)
        ->assertJsonPath('data.reports.1.compliancePercent', 50);
});

it('includes a brand bucket for a requirement brand with no certs', function () {
    $u = pluginTestUser('rooftop_owner');

    oemReq(['brand' => 'Ford', 'certification_name' => 'F-Req']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/compliance-report')->assertOk()
        ->assertJsonPath('data.reports.0.brand', 'Ford')
        ->assertJsonPath('data.reports.0.totalRequired', 1)
        ->assertJsonPath('data.reports.0.current', 0)
        ->assertJsonPath('data.reports.0.compliancePercent', 0)
        ->assertJsonCount(0, 'data.reports.0.rows');
});

it('emits per-cert rows with the expected shape', function () {
    $u = pluginTestUser('rooftop_owner');

    $staffId = (string) Str::uuid();
    oemCertReport([
        'brand' => 'Toyota',
        'status' => 'current',
        'staff_id' => $staffId,
        'staff_name' => 'Row Staffer',
        'department' => 'Sales',
        'certification_name' => 'Master Cert',
        'expiry_date' => now()->addDays(120)->format('Y-m-d'),
    ]);

    $res = $this->actingAs($u)->getJson('/api/v1/oem-cert/compliance-report')->assertOk();

    $res->assertJsonPath('data.reports.0.rows.0.staffId', $staffId)
        ->assertJsonPath('data.reports.0.rows.0.staffName', 'Row Staffer')
        ->assertJsonPath('data.reports.0.rows.0.department', 'Sales')
        ->assertJsonPath('data.reports.0.rows.0.brand', 'Toyota')
        ->assertJsonPath('data.reports.0.rows.0.certificationName', 'Master Cert')
        ->assertJsonPath('data.reports.0.rows.0.status', 'current')
        ->assertJsonPath('data.reports.0.rows.0.daysRemaining', 120);
});

it('narrows the compliance report with the brand query filter', function () {
    $u = pluginTestUser('rooftop_owner');

    oemReq(['brand' => 'Toyota']);
    oemReq(['brand' => 'Honda']);
    oemCertReport(['brand' => 'Toyota', 'status' => 'current']);
    oemCertReport(['brand' => 'Honda', 'status' => 'current']);

    $res = $this->actingAs($u)->getJson('/api/v1/oem-cert/compliance-report?brand=Toyota')->assertOk();

    $res->assertJsonCount(1, 'data.reports')
        ->assertJsonPath('data.reports.0.brand', 'Toyota')
        ->assertJsonPath('data.reports.0.totalRequired', 1)
        ->assertJsonPath('data.reports.0.current', 1);
});

it('excludes soft-deleted certs and inactive/deleted requirements from the report', function () {
    $u = pluginTestUser('rooftop_owner');

    oemReq(['brand' => 'Toyota', 'certification_name' => 'Active-Req']);
    oemReq(['brand' => 'Toyota', 'certification_name' => 'Inactive-Req', 'is_active' => false]);
    $deletedReq = oemReq(['brand' => 'Toyota', 'certification_name' => 'Deleted-Req']);
    $deletedReq->update(['deleted_at' => now()]);

    oemCertReport(['brand' => 'Toyota', 'status' => 'current']);
    $deletedCert = oemCertReport(['brand' => 'Toyota', 'status' => 'current', 'staff_name' => 'Deleted Cert']);
    $deletedCert->update(['deleted_at' => now()]);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/compliance-report')->assertOk()
        ->assertJsonPath('data.reports.0.brand', 'Toyota')
        ->assertJsonPath('data.reports.0.totalRequired', 1)
        ->assertJsonPath('data.reports.0.current', 1)
        ->assertJsonCount(1, 'data.reports.0.rows');
});

it('forbids read_only_auditor (view but not reports.view) from the compliance report', function () {
    $u = pluginTestUser('read_only_auditor');

    $this->actingAs($u)->getJson('/api/v1/oem-cert/compliance-report')->assertForbidden();
});
