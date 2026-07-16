<?php

declare(strict_types=1);

/**
 * Dashboard widgets for the plugin — ports widgets.ts:
 *   totalCertifications (count of all certs, no status filter), complianceRate
 *   (pct in raw 'current' status), byStatus (donut grouped by raw status with
 *   severity colors), expiringSoon (≤5 certs expiring within 60 days, ordered by
 *   expiry_date). All four gated on oem_cert.view.rooftop.
 *
 * The resolver closures read through the tenant-scoped model, so we bind a
 * TenantContext for the seeded tenant and seed rows with withoutTenantScope().
 */

use App\Plugins\PluginManifest;
use App\Support\TenantContext;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;
use Vctrs\Plugins\VbOemCert\OemCertServiceProvider;

require_once __DIR__.'/oc_bootstrap.php';

const OEMW_TENANT = PLUGIN_TEST_TENANT;
const OEMW_OTHER_TENANT = '22222222-2222-2222-2222-222222222222';

beforeEach(function () {
    ocRunMigrations();
    app()->instance(TenantContext::class, new TenantContext(
        '00000000-0000-0000-0000-000000000001', 'rooftop', OEMW_TENANT, 'trace'
    ));
});

function oemwCert(array $attrs = []): StaffCertification
{
    static $seq = 0;
    $seq++;

    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => OEMW_TENANT,
        'staff_name' => 'Staffer '.$seq,
        'certification_name' => 'Cert '.$seq,
        'brand' => 'Toyota',
        'status' => 'pending',
    ], $attrs));
}

function oemwProvider(): OemCertServiceProvider
{
    $manifest = PluginManifest::fromArray(
        json_decode((string) file_get_contents(ocSrc().'/manifest.json'), true),
    );

    return new OemCertServiceProvider($manifest, ocSrc());
}

// ── provider registers exactly core's key set ────────────────────────────────

it('registers exactly the four core widget keys', function () {
    expect(array_keys(oemwProvider()->widgets()))->toEqualCanonicalizing([
        'oem_cert.totalCertifications',
        'oem_cert.complianceRate',
        'oem_cert.byStatus',
        'oem_cert.expiringSoon',
    ]);
});

// ── totalCertifications ──────────────────────────────────────────────────────

it('totalCertifications counts all tenant certs regardless of status, gated on view.rooftop', function () {
    oemwCert(['status' => 'current']);
    oemwCert(['status' => 'expired']);
    oemwCert(['status' => 'pending']);
    // Another tenant — excluded by the tenant scope.
    oemwCert(['tenant_id' => OEMW_OTHER_TENANT, 'status' => 'current']);

    $widgets = oemwProvider()->widgets();
    expect($widgets)->toHaveKey('oem_cert.totalCertifications');

    [$permission, $resolver] = $widgets['oem_cert.totalCertifications'];
    expect($permission)->toBe('oem_cert.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('metric')
        ->and($result['payload'])->toHaveKey('value')
        ->and($result['payload']['value'])->toBe(3);
});

// ── complianceRate ───────────────────────────────────────────────────────────

it('complianceRate is the pct of raw current-status certs, gated on view.rooftop', function () {
    oemwCert(['status' => 'current']);
    oemwCert(['status' => 'current']);
    oemwCert(['status' => 'expired']);
    oemwCert(['status' => 'pending']);

    [$permission, $resolver] = oemwProvider()->widgets()['oem_cert.complianceRate'];
    expect($permission)->toBe('oem_cert.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('metric')
        ->and($result['payload'])->toHaveKey('value')
        ->and($result['payload']['value'])->toBe(50)
        ->and($result['payload']['unit'])->toBe('%');
});

it('complianceRate is 0 when there are no certifications', function () {
    $result = oemwProvider()->widgets()['oem_cert.complianceRate'][1]();
    expect($result['payload']['value'])->toBe(0);
});

// ── byStatus ─────────────────────────────────────────────────────────────────

it('byStatus builds status-grouped donut slices with severity colors, gated on view.rooftop', function () {
    oemwCert(['status' => 'current']);
    oemwCert(['status' => 'current']);
    oemwCert(['status' => 'expired']);

    [$permission, $resolver] = oemwProvider()->widgets()['oem_cert.byStatus'];
    expect($permission)->toBe('oem_cert.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('chart')
        ->and($result['payload'])->toHaveKey('data');

    $data = collect($result['payload']['data']);
    expect($data)->toHaveCount(2);

    $current = $data->firstWhere('label', 'Current');
    expect($current['value'])->toBe(2)
        ->and($current['color'])->toBe('#22c55e');

    $expired = $data->firstWhere('label', 'Expired');
    expect($expired['value'])->toBe(1)
        ->and($expired['color'])->toBe('#ef4444');
});

// ── expiringSoon ─────────────────────────────────────────────────────────────

it('expiringSoon lists ≤5 certs expiring within 60 days, ordered by expiry, gated on view.rooftop', function () {
    // Inside the window (soonest first once ordered).
    oemwCert([
        'certification_name' => 'Master Tech',
        'staff_name' => 'Alice',
        'brand' => 'Toyota',
        'expiry_date' => now()->addDays(10)->format('Y-m-d'),
    ]);
    oemwCert(['expiry_date' => now()->addDays(45)->format('Y-m-d')]);
    // Outside the window — excluded.
    oemwCert(['expiry_date' => now()->addDays(120)->format('Y-m-d')]);
    // Already expired (before today) — excluded.
    oemwCert(['expiry_date' => now()->subDays(2)->format('Y-m-d')]);
    // No expiry date — excluded.
    oemwCert(['expiry_date' => null]);

    [$permission, $resolver] = oemwProvider()->widgets()['oem_cert.expiringSoon'];
    expect($permission)->toBe('oem_cert.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('list')
        ->and($result['payload']['rows'])->toHaveCount(2);

    $first = $result['payload']['rows'][0];
    expect($first['label'])->toBe('Master Tech — Alice')
        ->and($first['sublabel'])->toBe('Toyota')
        ->and($first['value'])->toBeString()
        ->and($first['value'])->toStartWith('Expires ')
        ->and($first['href'])->toBe('/dashboard/plugins/vb-oem-cert/view');
});
