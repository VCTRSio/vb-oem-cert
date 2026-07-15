<?php

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
});

// -----------------------------------------------------------------------
// Part A: HTTP admin CRUD via CertificationAdminController (JSON admin base)
// -----------------------------------------------------------------------

it('rooftop_owner can update a cert via the admin route and it is audited', function () {
    $c = StaffCertification::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Admin Test Staffer',
        'certification_name' => 'Admin Test Cert',
        'brand' => 'Toyota',
        'status' => 'pending',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}/admin", ['status' => 'expired', 'notes' => 'x'])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $c->refresh();
    expect($c->status)->toBe('expired')
        ->and($c->notes)->toBe('x')
        ->and($c->edit_count)->toBe(1);

    expect(DB::table('audit_events')
        ->where('resource_type', 'oem_cert_staff_certifications')
        ->where('resource_id', $c->id)
        ->count())->toBeGreaterThan(0);
});

it('rooftop_owner can soft-delete and restore a cert', function () {
    $c = StaffCertification::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Delete Test Staffer',
        'certification_name' => 'Delete Test Cert',
        'brand' => 'Honda',
        'status' => 'pending',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->deleteJson("/api/v1/oem-cert/certifications/{$c->id}/admin", ['reason' => 'test removal'])
        ->assertOk();

    $c->refresh();
    expect($c->deleted_at)->not->toBeNull()
        ->and($c->delete_reason)->toBe('test removal');

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/oem-cert/certifications/{$c->id}/admin/restore")
        ->assertOk();

    $c->refresh();
    expect($c->deleted_at)->toBeNull();
});

it('employee (no oem_cert.admin.manage.rooftop) is forbidden from cert admin actions', function () {
    $c = StaffCertification::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Forbidden Staffer',
        'certification_name' => 'Forbidden Cert',
        'brand' => 'Ford',
        'status' => 'pending',
    ]);

    $this->actingAs(pluginTestUser('employee'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}/admin", ['status' => 'expired'])
        ->assertForbidden();
});

// -----------------------------------------------------------------------
// Part B: oem_cert.issued feed emit on cert creation (self-contained via
// Event::fake — the Feed plugin is absent in the standalone harness; the
// cross-plugin FeedEvent-consumer assertion stays in the core suite). This
// proves the extracted slug literal: pluginNamespace/sourceType = 'vb-oem-cert'.
// -----------------------------------------------------------------------

it('cert creation emits an oem_cert.issued feed event with the vb-oem-cert namespace', function () {
    Event::fake([FeedEventRequested::class]);

    $this->actingAs(pluginTestUser())->postJson('/api/v1/oem-cert/certifications', [
        'staffName' => 'Feed Test Staffer',
        'brand' => 'Nissan',
        'certificationName' => 'Feed Test Cert',
        'issuedDate' => '2026-01-15',
        'expiryDate' => '2027-01-15',
        'score' => 90,
    ])->assertOk();

    Event::assertDispatched(FeedEventRequested::class, function (FeedEventRequested $e) {
        return $e->eventType === 'oem_cert.issued'
            && $e->pluginNamespace === 'vb-oem-cert'
            && $e->sourceType === 'vb-oem-cert';
    });
});
