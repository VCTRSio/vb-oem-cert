<?php

use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

function oemCertWrite(array $overrides = []): StaffCertification
{
    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Write Test Staffer',
        'certification_name' => 'Write Test Cert',
        'brand' => 'Toyota',
        'status' => 'pending',
    ], $overrides));
}

beforeEach(function () {
    ocInstallForTest();
});

// ── update: status recompute from expiryDate (core 30-day computeCertStatus) ────

it('recomputes status to current when expiryDate is far in the future', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", [
            'expiryDate' => now()->addYears(2)->format('Y-m-d'),
        ])->assertOk()->assertJsonPath('status', 'success');

    expect($c->refresh()->status)->toBe('current');
});

it('recomputes status to expiring_soon when expiryDate is within 30 days', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", [
            'expiryDate' => now()->addDays(15)->format('Y-m-d'),
        ])->assertOk();

    expect($c->refresh()->status)->toBe('expiring_soon');
});

it('recomputes status to expired when expiryDate is in the past', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", [
            'expiryDate' => now()->subDays(5)->format('Y-m-d'),
        ])->assertOk();

    expect($c->refresh()->status)->toBe('expired');
});

it('recomputes status to pending when expiryDate is cleared to null', function () {
    $c = oemCertWrite(['status' => 'current']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", [
            'expiryDate' => null,
        ])->assertOk();

    expect($c->refresh()->status)->toBe('pending');
});

// ── update: partial field persistence + explicit status ────────────────────────

it('persists score and notes on a partial update', function () {
    $c = oemCertWrite(['score' => 10, 'notes' => 'old']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", [
            'score' => 95,
            'notes' => 'updated note',
        ])->assertOk();

    $c->refresh();
    expect($c->score)->toBe(95)
        ->and($c->notes)->toBe('updated note');
});

it('honors an explicit status when expiryDate is absent', function () {
    $c = oemCertWrite(['status' => 'pending']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", [
            'status' => 'expired',
        ])->assertOk();

    expect($c->refresh()->status)->toBe('expired');
});

it('does not stamp admin edit columns on a manage-tier update', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", ['notes' => 'x'])
        ->assertOk();

    $c->refresh();
    expect($c->edit_count)->toBe(0)
        ->and($c->edited_at)->toBeNull();
});

// ── destroy: soft delete (T2A-26) ──────────────────────────────────────────────

it('soft-deletes a certification and removes it from active()', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->deleteJson("/api/v1/oem-cert/certifications/{$c->id}")
        ->assertOk();

    $c->refresh();
    expect($c->deleted_at)->not->toBeNull()
        ->and($c->deleted_by_id)->not->toBeNull();

    expect(StaffCertification::query()->active()->where('id', $c->id)->exists())
        ->toBeFalse();
});

// ── authorization ──────────────────────────────────────────────────────────────

it('forbids an employee (no manage) from updating a certification', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('employee'))
        ->putJson("/api/v1/oem-cert/certifications/{$c->id}", ['notes' => 'x'])
        ->assertForbidden();
});

it('forbids a department_manager (no manage) from deleting a certification', function () {
    $c = oemCertWrite();

    $this->actingAs(pluginTestUser('department_manager'))
        ->deleteJson("/api/v1/oem-cert/certifications/{$c->id}")
        ->assertForbidden();
});

// ── not found / cross-tenant isolation ─────────────────────────────────────────

it('returns 404 when updating an unknown certification id', function () {
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson('/api/v1/oem-cert/certifications/'.Str::uuid(), ['notes' => 'x'])
        ->assertNotFound();
});

it('returns 404 when updating a certification from another tenant', function () {
    $other = StaffCertification::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => '22222222-2222-2222-2222-222222222222',
        'staff_name' => 'Other Tenant Staffer',
        'certification_name' => 'Other Tenant Cert',
        'brand' => 'Ford',
        'status' => 'pending',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/oem-cert/certifications/{$other->id}", ['notes' => 'x'])
        ->assertNotFound();
});

it('returns 404 when deleting a certification from another tenant', function () {
    $other = StaffCertification::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => '22222222-2222-2222-2222-222222222222',
        'staff_name' => 'Other Tenant Staffer',
        'certification_name' => 'Other Tenant Cert',
        'brand' => 'Ford',
        'status' => 'pending',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->deleteJson("/api/v1/oem-cert/certifications/{$other->id}")
        ->assertNotFound();
});
