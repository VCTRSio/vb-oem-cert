<?php

use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
});

/**
 * Seed the acting rooftop (PLUGIN_TEST_TENANT) as a real rooftops row under a
 * group, plus a SECOND sibling rooftop in the same group.
 *
 * @return array{agencyId:string,groupId:string,rooftopA:string,rooftopB:string}
 */
function aoSeedHierarchy(): array
{
    $agencyId = (string) Str::uuid();
    $groupId = (string) Str::uuid();
    $rooftopA = PLUGIN_TEST_TENANT;
    $rooftopB = (string) Str::uuid();

    DB::table('agencies')->insert([
        'id' => $agencyId, 'name' => 'AO Agency', 'slug' => 'ao-agency-'.substr($agencyId, 0, 8),
    ]);
    DB::table('groups')->insert([
        'id' => $groupId, 'agency_id' => $agencyId, 'name' => 'AO Group', 'slug' => 'ao-group-'.substr($groupId, 0, 8),
    ]);
    DB::table('rooftops')->insert([
        ['id' => $rooftopA, 'group_id' => $groupId, 'legal_name' => 'AO Rooftop A LLC',
            'display_name' => 'AO Rooftop A', 'rooftop_code' => 'AOA', 'slug' => 'ao-rooftop-a-'.substr($rooftopA, 0, 8)],
        ['id' => $rooftopB, 'group_id' => $groupId, 'legal_name' => 'AO Rooftop B LLC',
            'display_name' => 'AO Rooftop B', 'rooftop_code' => 'AOB', 'slug' => 'ao-rooftop-b-'.substr($rooftopB, 0, 8)],
    ]);

    return ['agencyId' => $agencyId, 'groupId' => $groupId, 'rooftopA' => $rooftopA, 'rooftopB' => $rooftopB];
}

function aoAgencyUser(string $agencyId, string $role = 'agency_owner'): User
{
    $u = User::create([
        'email' => uniqid('aoa', true).'@x.co',
        'display_name' => 'AO Agency Tester',
        'status' => 'active',
    ]);

    Membership::create([
        'user_id' => $u->id,
        'tenant_type' => 'agency',
        'tenant_id' => $agencyId,
        'role_key' => $role,
        'status' => 'active',
    ]);

    return $u;
}

function aoCert(string $tenantId, string $status, array $overrides = []): StaffCertification
{
    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => $tenantId,
        'staff_name' => 'AO Staffer',
        'certification_name' => 'AO Cert',
        'brand' => 'Toyota',
        'status' => $status,
    ], $overrides));
}

it('rolls up per-rooftop compliance for every rooftop in the group', function () {
    $ids = aoSeedHierarchy();
    $agencyUser = aoAgencyUser($ids['agencyId']);

    aoCert($ids['rooftopA'], 'current');
    aoCert($ids['rooftopA'], 'current');
    aoCert($ids['rooftopA'], 'expiring_soon');
    aoCert($ids['rooftopA'], 'expired');

    aoCert($ids['rooftopB'], 'current');
    aoCert($ids['rooftopB'], 'pending');

    $res = $this->actingAs($agencyUser)->getJson('/api/v1/oem-cert/agency-overview')->assertOk();

    $res->assertJsonCount(2, 'data.rooftops');

    $rooftops = collect($res->json('data.rooftops'))->keyBy('rooftopId');

    $a = $rooftops[$ids['rooftopA']];
    expect($a['displayName'])->toBe('AO Rooftop A');
    expect($a['rooftopCode'])->toBe('AOA');
    expect($a['total'])->toBe(4);
    expect($a['current'])->toBe(2);
    expect($a['expiringSoon'])->toBe(1);
    expect($a['expired'])->toBe(1);
    expect($a['pending'])->toBe(0);
    expect($a['compliancePercent'])->toBe(50);

    $b = $rooftops[$ids['rooftopB']];
    expect($b['total'])->toBe(2);
    expect($b['current'])->toBe(1);
    expect($b['pending'])->toBe(1);
    expect($b['compliancePercent'])->toBe(50);
});

it('includes a rooftop with no certs as a zeroed row', function () {
    $ids = aoSeedHierarchy();
    $agencyUser = aoAgencyUser($ids['agencyId']);

    aoCert($ids['rooftopA'], 'current');

    $res = $this->actingAs($agencyUser)->getJson('/api/v1/oem-cert/agency-overview')->assertOk();

    $res->assertJsonCount(2, 'data.rooftops');
    $rooftops = collect($res->json('data.rooftops'))->keyBy('rooftopId');

    $b = $rooftops[$ids['rooftopB']];
    expect($b['total'])->toBe(0);
    expect($b['current'])->toBe(0);
    expect($b['expiringSoon'])->toBe(0);
    expect($b['expired'])->toBe(0);
    expect($b['pending'])->toBe(0);
    expect($b['compliancePercent'])->toBe(0);
});

it('excludes soft-deleted certs from the rollup counts', function () {
    $ids = aoSeedHierarchy();
    $agencyUser = aoAgencyUser($ids['agencyId']);

    aoCert($ids['rooftopA'], 'current');
    $deleted = aoCert($ids['rooftopA'], 'current');
    $deleted->update(['deleted_at' => now()]);

    $res = $this->actingAs($agencyUser)->getJson('/api/v1/oem-cert/agency-overview')->assertOk();

    $rooftops = collect($res->json('data.rooftops'))->keyBy('rooftopId');
    $a = $rooftops[$ids['rooftopA']];
    expect($a['total'])->toBe(1);
    expect($a['current'])->toBe(1);
    expect($a['compliancePercent'])->toBe(100);
});

it('rolls up rooftops across all groups when acting as an agency tenant', function () {
    $agencyId = (string) Str::uuid();
    $groupId = (string) Str::uuid();
    $rooftopId = (string) Str::uuid();

    DB::table('agencies')->insert([
        'id' => $agencyId, 'name' => 'AO Agency2', 'slug' => 'ao-agency2-'.substr($agencyId, 0, 8),
    ]);
    DB::table('groups')->insert([
        'id' => $groupId, 'agency_id' => $agencyId, 'name' => 'AO Group2', 'slug' => 'ao-group2-'.substr($groupId, 0, 8),
    ]);
    DB::table('rooftops')->insert([
        'id' => $rooftopId, 'group_id' => $groupId, 'legal_name' => 'AO Rooftop C LLC',
        'display_name' => 'AO Rooftop C', 'rooftop_code' => 'AOC', 'slug' => 'ao-rooftop-c-'.substr($rooftopId, 0, 8),
    ]);

    $agencyUser = aoAgencyUser($agencyId);

    aoCert($rooftopId, 'current');
    aoCert($rooftopId, 'expired');

    $res = $this->actingAs($agencyUser)->getJson('/api/v1/oem-cert/agency-overview')->assertOk();

    $res->assertJsonCount(1, 'data.rooftops')
        ->assertJsonPath('data.rooftops.0.rooftopId', $rooftopId)
        ->assertJsonPath('data.rooftops.0.total', 2)
        ->assertJsonPath('data.rooftops.0.current', 1)
        ->assertJsonPath('data.rooftops.0.expired', 1)
        ->assertJsonPath('data.rooftops.0.compliancePercent', 50);
});

it('forbids a user without oem_cert.view.agency', function () {
    $this->actingAs(pluginTestUser('employee'))
        ->getJson('/api/v1/oem-cert/agency-overview')
        ->assertForbidden();
});

it('forbids a rooftop_owner who holds only oem_cert.reports.view.rooftop (regate to view.agency)', function () {
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/oem-cert/agency-overview')
        ->assertForbidden();
});
