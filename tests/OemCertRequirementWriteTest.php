<?php

use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\Requirement;

require_once __DIR__.'/oc_bootstrap.php';

function oemRequirement(array $overrides = []): Requirement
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

it('filters the requirements index by brand', function () {
    $u = pluginTestUser();
    oemRequirement(['brand' => 'Toyota', 'certification_name' => 'A']);
    oemRequirement(['brand' => 'Honda', 'certification_name' => 'B']);

    $this->actingAs($u)->getJson('/api/v1/oem-cert/requirements?brand=Honda')
        ->assertOk()
        ->assertJsonCount(1, 'data.requirements')
        ->assertJsonPath('data.requirements.0.brand', 'Honda');

    $this->actingAs($u)->getJson('/api/v1/oem-cert/requirements')
        ->assertOk()
        ->assertJsonCount(2, 'data.requirements');
});

it('updates a requirement and persists the changes', function () {
    $u = pluginTestUser();
    $req = oemRequirement();

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$req->id, [
        'brand' => 'Honda',
        'certificationName' => 'Updated Cert',
        'renewalFrequencyMonths' => 24,
        'minPassingScore' => 90,
    ])->assertOk();

    $fresh = Requirement::withoutTenantScope()->findOrFail($req->id);
    expect($fresh->brand)->toBe('Honda')
        ->and($fresh->certification_name)->toBe('Updated Cert')
        ->and($fresh->renewal_frequency_months)->toBe(24)
        ->and($fresh->min_passing_score)->toBe(90);
});

it('leaves omitted fields intact on a partial update', function () {
    $u = pluginTestUser();
    $req = oemRequirement(['brand' => 'Toyota', 'description' => 'Keep me']);

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$req->id, [
        'brand' => 'Nissan',
    ])->assertOk();

    $fresh = Requirement::withoutTenantScope()->findOrFail($req->id);
    expect($fresh->brand)->toBe('Nissan')
        ->and($fresh->description)->toBe('Keep me')
        ->and($fresh->certification_name)->toBe('Master Sales Certification')
        ->and($fresh->renewal_frequency_months)->toBe(12);
});

it('does not stamp admin edit columns on a manage-tier update', function () {
    $u = pluginTestUser();
    $req = oemRequirement();

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$req->id, [
        'brand' => 'Honda',
    ])->assertOk();

    $fresh = Requirement::withoutTenantScope()->findOrFail($req->id);
    expect($fresh->edit_count)->toBe(0)
        ->and($fresh->edited_at)->toBeNull()
        ->and($fresh->edited_by_id)->toBeNull();
});

it('hides a requirement from the active list when isActive is set false via update', function () {
    $u = pluginTestUser();
    $req = oemRequirement(['brand' => 'Toyota', 'certification_name' => 'Deactivated']);
    $active = oemRequirement(['brand' => 'Honda', 'certification_name' => 'Still Active']);

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$req->id, [
        'isActive' => false,
    ])->assertOk();

    expect(Requirement::withoutTenantScope()->findOrFail($req->id)->is_active)->toBeFalse();

    $this->actingAs($u)->getJson('/api/v1/oem-cert/requirements')
        ->assertOk()
        ->assertJsonCount(1, 'data.requirements')
        ->assertJsonPath('data.requirements.0.id', $active->id)
        ->assertJsonPath('data.requirements.0.certification_name', 'Still Active');
});

it('returns 404 when updating a requirement belonging to another tenant', function () {
    $u = pluginTestUser('rooftop_owner');
    $other = Requirement::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => (string) Str::uuid(),
        'brand' => 'Toyota',
        'certification_name' => 'Foreign Cert',
        'description' => 'Belongs to another tenant',
        'renewal_frequency_months' => 12,
        'min_passing_score' => 80,
        'required_training_hours' => 10,
        'training_module_key' => 'mod-x',
        'is_active' => true,
    ]);

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$other->id, [
        'brand' => 'Honda',
    ])->assertNotFound();

    $this->actingAs($u)->deleteJson('/api/v1/oem-cert/requirements/'.$other->id)
        ->assertNotFound();
});

it('deactivates a requirement via destroy without soft-deleting the row', function () {
    $u = pluginTestUser();
    $req = oemRequirement();

    $this->actingAs($u)->deleteJson('/api/v1/oem-cert/requirements/'.$req->id)
        ->assertOk();

    $fresh = Requirement::withoutTenantScope()->findOrFail($req->id);
    expect($fresh->is_active)->toBeFalse()
        ->and($fresh->deleted_at)->toBeNull();
});

it('forbids update and destroy for a user lacking the write permission', function () {
    $u = pluginTestUser('employee');
    $req = oemRequirement();

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$req->id, [
        'brand' => 'Honda',
    ])->assertForbidden();

    $this->actingAs($u)->deleteJson('/api/v1/oem-cert/requirements/'.$req->id)
        ->assertForbidden();
});

it('returns 404 when updating or deleting an unknown requirement', function () {
    $u = pluginTestUser();
    $unknown = '00000000-0000-0000-0000-000000000000';

    $this->actingAs($u)->putJson('/api/v1/oem-cert/requirements/'.$unknown, [
        'brand' => 'Honda',
    ])->assertNotFound();

    $this->actingAs($u)->deleteJson('/api/v1/oem-cert/requirements/'.$unknown)
        ->assertNotFound();
});
