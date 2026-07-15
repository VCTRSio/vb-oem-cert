<?php

use App\Audit\AuditableRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\Requirement;

require_once __DIR__.'/oc_bootstrap.php';

function oemAdminRequirement(array $overrides = []): Requirement
{
    return Requirement::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'brand' => 'Toyota',
        'certification_name' => 'Master Sales Certification',
        'description' => 'Original description',
        'renewal_frequency_months' => 12,
        'min_passing_score' => 80,
        'required_training_hours' => 10,
        'training_module_key' => 'mod-a',
        'is_active' => true,
    ], $overrides));
}

beforeEach(function () {
    ocInstallForTest();
});

it('rooftop_owner can admin-update a requirement: bumps edit_count and audits', function () {
    $req = oemAdminRequirement();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/requirements/{$req->id}/admin", [
            'brand' => 'Honda',
            'renewal_frequency_months' => 24,
        ])->assertOk()->assertJsonPath('status', 'success');

    $req->refresh();
    expect($req->brand)->toBe('Honda')
        ->and($req->renewal_frequency_months)->toBe(24)
        ->and($req->edit_count)->toBe(1)
        ->and($req->edited_at)->not->toBeNull()
        ->and($req->edited_by_id)->not->toBeNull();

    expect(DB::table('audit_events')
        ->where('resource_type', 'oem_cert_requirements')
        ->where('resource_id', $req->id)
        ->count())->toBeGreaterThan(0);
});

it('rooftop_owner can soft-delete and restore a requirement', function () {
    $req = oemAdminRequirement(['brand' => 'Honda']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->deleteJson("/api/v1/oem-cert/requirements/{$req->id}/admin", ['reason' => 'obsolete program'])
        ->assertOk();

    $req->refresh();
    expect($req->deleted_at)->not->toBeNull()
        ->and($req->delete_reason)->toBe('obsolete program')
        ->and($req->deleted_by_id)->not->toBeNull();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/oem-cert/requirements/{$req->id}/admin/restore")
        ->assertOk();

    $req->refresh();
    expect($req->deleted_at)->toBeNull()
        ->and($req->delete_reason)->toBeNull()
        ->and($req->deleted_by_id)->toBeNull();
});

it('excludes a soft-deleted requirement from the active index', function () {
    $u = pluginTestUser('rooftop_owner');
    $deleted = oemAdminRequirement(['brand' => 'Toyota', 'certification_name' => 'Removed']);
    $kept = oemAdminRequirement(['brand' => 'Honda', 'certification_name' => 'Kept']);

    $this->actingAs($u)->deleteJson("/api/v1/oem-cert/requirements/{$deleted->id}/admin")
        ->assertOk();

    $this->actingAs($u)->getJson('/api/v1/oem-cert/requirements')
        ->assertOk()
        ->assertJsonCount(1, 'data.requirements')
        ->assertJsonPath('data.requirements.0.id', $kept->id);
});

it('employee (no oem_cert.admin.manage.rooftop) is forbidden from requirement admin actions', function () {
    $req = oemAdminRequirement();

    $this->actingAs(pluginTestUser('employee'))
        ->putJson("/api/v1/oem-cert/requirements/{$req->id}/admin", ['brand' => 'Honda'])
        ->assertForbidden();

    $this->actingAs(pluginTestUser('employee'))
        ->deleteJson("/api/v1/oem-cert/requirements/{$req->id}/admin")
        ->assertForbidden();

    $this->actingAs(pluginTestUser('employee'))
        ->postJson("/api/v1/oem-cert/requirements/{$req->id}/admin/restore")
        ->assertForbidden();
});

it('returns 404 for admin actions on another tenant\'s requirement', function () {
    $other = Requirement::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => (string) Str::uuid(),
        'brand' => 'Toyota',
        'certification_name' => 'Foreign',
        'renewal_frequency_months' => 12,
        'is_active' => true,
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/requirements/{$other->id}/admin", ['brand' => 'Honda'])
        ->assertNotFound();
});

it('registers oem_cert_requirements for audit-restore (core registerRestorer parity)', function () {
    expect(AuditableRegistry::modelForTable('oem_cert_requirements'))->toBe(Requirement::class);
});
