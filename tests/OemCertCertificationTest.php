<?php

use App\Plugins\PluginManager;
use Illuminate\Support\Str;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbOemCert\Models\Requirement;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

function oemCert(array $overrides = []): StaffCertification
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

beforeEach(function () {
    ocInstallForTest();
});

it('discovers the installed vb-oem-cert manifest and nav item', function () {
    $mgr = app(PluginManager::class);

    expect($mgr->manifest('vb-oem-cert'))->not->toBeNull()
        ->and(array_column($mgr->navItems(), 'key'))->toContain('oem-cert');
});

it('returns the compliance overview with computed statuses for a permitted user', function () {
    $u = pluginTestUser();
    oemCert(['expiry_date' => now()->addYears(2)->format('Y-m-d')]);   // current
    oemCert(['expiry_date' => now()->addDays(30)->format('Y-m-d')]);   // expiring_soon
    oemCert(['expiry_date' => now()->subDays(5)->format('Y-m-d')]);    // expired

    $this->actingAs($u)->getJson('/api/v1/oem-cert/overview')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonCount(3, 'data.certifications')
        ->assertJsonPath('data.stats.total', 3)
        ->assertJsonPath('data.stats.current', 1)
        ->assertJsonPath('data.stats.expiringSoon', 1)
        ->assertJsonPath('data.stats.expired', 1);
});

it('denies the overview without an oem_cert permission', function () {
    $u = pluginTestUser('billing_manager');

    $this->actingAs($u)->getJson('/api/v1/oem-cert/overview')->assertForbidden();
});

it('creates a staff certification via the write path', function () {
    $u = pluginTestUser();

    $this->actingAs($u)->postJson('/api/v1/oem-cert/certifications', [
        'staffName' => 'Jane Doe',
        'brand' => 'Honda',
        'certificationName' => 'Service Advisor',
        'issuedDate' => '2026-01-15',
        'expiryDate' => '2027-01-15',
        'score' => 88,
    ])->assertOk()->assertJsonPath('status', 'success');

    $cert = StaffCertification::withoutTenantScope()
        ->where('staff_name', 'Jane Doe')->first();

    expect($cert)->not->toBeNull()
        ->and($cert->brand)->toBe('Honda')
        ->and($cert->score)->toBe(88)
        ->and($cert->tenant_id)->toBe(PLUGIN_TEST_TENANT);
});

it('rejects an invalid certification payload', function () {
    $u = pluginTestUser();

    $this->actingAs($u)->postJson('/api/v1/oem-cert/certifications', [
        'staffName' => '',
        'brand' => 'Honda',
    ])->assertStatus(422)->assertJsonValidationErrors(['staffName', 'certificationName']);
});

it('lists and creates requirements', function () {
    $u = pluginTestUser();

    $this->actingAs($u)->postJson('/api/v1/oem-cert/requirements', [
        'brand' => 'Toyota',
        'certificationName' => 'Master Sales Certification',
        'renewalFrequencyMonths' => 12,
        'minPassingScore' => 80,
    ])->assertOk()->assertJsonPath('status', 'success');

    expect(
        Requirement::withoutTenantScope()
            ->where('certification_name', 'Master Sales Certification')->exists(),
    )->toBeTrue();

    $this->actingAs($u)->getJson('/api/v1/oem-cert/requirements')
        ->assertOk()
        ->assertJsonCount(1, 'data.requirements');
});

it('returns the per-staff certification detail', function () {
    $u = pluginTestUser();
    $staffId = (string) Str::uuid();
    oemCert(['staff_id' => $staffId, 'expiry_date' => now()->addYears(1)->format('Y-m-d')]);
    oemCert(['staff_id' => $staffId, 'brand' => 'Honda', 'certification_name' => 'Other Cert']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/staff/'.$staffId)
        ->assertOk()
        ->assertJsonPath('data.staff.name', 'Test Staffer')
        ->assertJsonCount(2, 'data.certifications');

    $this->actingAs($u)
        ->getJson('/api/v1/oem-cert/staff/'.Str::uuid())
        ->assertNotFound();
});

/**
 * Bind a stub StaffDirectory whose lookup() returns work_email ONLY when the
 * caller passes includePii: true — so the assertion also proves the controller
 * forwards includePii: true exactly when the PII ability is present. Mirrors the
 * real core seam (StaffDirectory::lookup(..., includePii) → work_email).
 */
function ocBindStaffDirectoryStub(string $expectedStaffId, string $workEmail): void
{
    app()->instance(StaffDirectory::class, new class($expectedStaffId, $workEmail) extends StaffDirectory
    {
        public function __construct(private string $expectedStaffId, private string $workEmail) {}

        public function lookup(string $tenantType, string $tenantId, string $id, bool $includePii = false): ?array
        {
            if ($id !== $this->expectedStaffId) {
                return null;
            }

            return $includePii
                ? ['id' => $id, 'work_email' => $this->workEmail]
                : ['id' => $id];
        }
    });
}

it('resolves the staff-detail email LIVE from StaffDirectory work_email when the caller holds staff.pii.view.rooftop', function () {
    $staffId = (string) Str::uuid();
    oemCert(['staff_id' => $staffId, 'expiry_date' => now()->addYears(1)->format('Y-m-d')]);
    ocBindStaffDirectoryStub($staffId, 'live@rooftop.com');

    // rooftop_owner's bundle includes staff.pii.view.rooftop.
    $u = pluginTestUser('rooftop_owner');

    $this->actingAs($u)->getJson('/api/v1/oem-cert/staff/'.$staffId)
        ->assertOk()
        ->assertJsonPath('data.staff.name', 'Test Staffer')
        ->assertJsonPath('data.staff.email', 'live@rooftop.com');
});

it('returns a null staff-detail email when the caller lacks staff.pii.view.rooftop', function () {
    $staffId = (string) Str::uuid();
    oemCert(['staff_id' => $staffId, 'expiry_date' => now()->addYears(1)->format('Y-m-d')]);
    // Stub would happily hand back work_email — the gate, not the seam, must block it.
    ocBindStaffDirectoryStub($staffId, 'live@rooftop.com');

    // Keep oem_cert.view.rooftop (so /staff is reachable) but revoke the PII ability.
    $u = pluginTestUser('rooftop_owner', ['-staff.pii.view.rooftop']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/staff/'.$staffId)
        ->assertOk()
        ->assertJsonPath('data.staff.name', 'Test Staffer')
        ->assertJsonPath('data.staff.email', null);
});

it('returns a null staff-detail email for a PII-holder when the directory has no matching record', function () {
    $staffId = (string) Str::uuid();
    oemCert(['staff_id' => $staffId, 'expiry_date' => now()->addYears(1)->format('Y-m-d')]);
    // Stub a directory MISS (lookup → null) for a different id, so this cert's
    // staff_id resolves to nothing even though the caller holds the PII ability.
    ocBindStaffDirectoryStub((string) Str::uuid(), 'unrelated@rooftop.com');

    $u = pluginTestUser('rooftop_owner');

    $this->actingAs($u)->getJson('/api/v1/oem-cert/staff/'.$staffId)
        ->assertOk()
        ->assertJsonPath('data.staff.email', null);
});

it('resolves the oem_cert.complianceRate widget', function () {
    $u = pluginTestUser();
    oemCert(['status' => 'current']);   // 1 of 2 current → 50%
    oemCert(['status' => 'expired']);

    $this->actingAs($u)->getJson('/api/v1/widgets/oem_cert.complianceRate')
        ->assertOk()
        ->assertJsonPath('data.payload.value', 50);
});
