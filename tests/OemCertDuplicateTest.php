<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
    $this->actingAs(pluginTestUser('rooftop_owner'));
    $this->staffId = (string) Str::uuid();
    $this->add = fn (string $name = 'Hybrid Technician', ?string $staffId = null) => $this->postJson('/api/v1/oem-cert/certifications', [
        'staffName' => 'Jane Doe',
        'staffId' => $staffId ?? $this->staffId,
        'brand' => 'Toyota',
        'certificationName' => $name,
    ]);
    $this->expectDuplicate = fn ($response) => $response->assertStatus(409)
        ->assertJsonPath('status', 'error')
        ->assertJsonPath('error', 'This staff member already has this certification for this brand.');
});

it('refuses a second active certification for the same staff member, brand and name', function () {
    ($this->add)()->assertOk();

    ($this->expectDuplicate)(($this->add)());

    expect(StaffCertification::query()->where('staff_id', $this->staffId)->count())->toBe(1);
});

it('lets a deleted certification be recorded again', function () {
    $id = ($this->add)()->assertOk()->json('data.id');
    $this->deleteJson("/api/v1/oem-cert/certifications/{$id}")->assertOk();

    ($this->add)()->assertOk();

    expect(StaffCertification::query()->active()->where('staff_id', $this->staffId)->count())->toBe(1);
});

it('refuses to restore a deleted certification that has since been recorded again', function () {
    $id = ($this->add)()->json('data.id');
    $this->deleteJson("/api/v1/oem-cert/certifications/{$id}")->assertOk();
    ($this->add)()->assertOk();

    ($this->expectDuplicate)($this->postJson("/api/v1/oem-cert/certifications/{$id}/admin/restore"));

    expect(StaffCertification::query()->find($id)->deleted_at)->not->toBeNull();
});

it('refuses an admin edit that would duplicate another certification', function () {
    ($this->add)()->assertOk();
    $id = ($this->add)('Diesel Technician')->assertOk()->json('data.id');

    ($this->expectDuplicate)($this->putJson("/api/v1/oem-cert/certifications/{$id}/admin", ['certification_name' => 'Hybrid Technician']));

    expect(StaffCertification::query()->find($id)->certification_name)->toBe('Diesel Technician');
});
