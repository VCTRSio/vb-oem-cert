<?php

use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbOemCert\Jobs\ExpiryCheckJob;
use Vctrs\Plugins\VbOemCert\Models\AlertLog;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

/**
 * QOL DIVERGENCE coverage: the alert90/60/30Enabled manifest flags — declared by
 * core but never read — now gate the matching threshold dispatch in ExpiryCheckJob.
 * setOverride/resolve read the admin-field defs through the manifest, so each test
 * installs+boots the plugin first.
 *
 * @param  array<string, mixed>  $overrides
 */
function oemGateCert(array $overrides = []): StaffCertification
{
    return StaffCertification::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_id' => '99999999-9999-9999-9999-999999999999',
        'staff_name' => 'Jane Tech',
        'certification_name' => 'Master Certified',
        'brand' => 'Toyota',
        'status' => 'current',
    ], $overrides));
}

beforeEach(function () {
    ocInstallForTest();
    config(['queue.default' => 'sync']);
});

// ── default (all flags true) is unchanged: a 20-day cert fires all three ────────

it('with all alert flags defaulting true, a 20-day cert still fires 30+60+90', function () {
    $cert = oemGateCert(['expiry_date' => now()->addDays(20)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->not->toBeNull()
        ->and($fresh->alert_60_sent_at)->not->toBeNull()
        ->and($fresh->alert_90_sent_at)->not->toBeNull();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->count())->toBe(3);
    Event::assertDispatchedTimes(TaskRequested::class, 3);
});

// ── alert30Enabled=false: 30 skipped (stamp null), 60+90 still fire ────────────

it('with alert30Enabled=false, a 20-day cert skips the 30-day alert but fires 60+90', function () {
    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', PLUGIN_TEST_TENANT, [
        'alert30Enabled' => false,
    ]);
    app()->forgetInstance(PluginSettings::class);

    $cert = oemGateCert(['expiry_date' => now()->addDays(20)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->toBeNull()
        ->and($fresh->alert_60_sent_at)->not->toBeNull()
        ->and($fresh->alert_90_sent_at)->not->toBeNull();

    $types = AlertLog::withoutTenantScope()->where('certification_id', $cert->id)
        ->pluck('alert_type')->sort()->values()->all();
    expect($types)->toBe(['60_day', '90_day']);
    Event::assertDispatchedTimes(TaskRequested::class, 2);
});

// ── alert90Enabled=false: 90 skipped (stamp null), 30+60 still fire ────────────

it('with alert90Enabled=false, a 20-day cert skips the 90-day alert but fires 30+60', function () {
    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', PLUGIN_TEST_TENANT, [
        'alert90Enabled' => false,
    ]);
    app()->forgetInstance(PluginSettings::class);

    $cert = oemGateCert(['expiry_date' => now()->addDays(20)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_90_sent_at)->toBeNull()
        ->and($fresh->alert_30_sent_at)->not->toBeNull()
        ->and($fresh->alert_60_sent_at)->not->toBeNull();

    $types = AlertLog::withoutTenantScope()->where('certification_id', $cert->id)
        ->pluck('alert_type')->sort()->values()->all();
    expect($types)->toBe(['30_day', '60_day']);
    Event::assertDispatchedTimes(TaskRequested::class, 2);
});

// ── all three flags false: no alerts fire, all stamps stay null ────────────────

it('with all three alert flags false, a 20-day cert fires nothing and leaves all stamps null', function () {
    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', PLUGIN_TEST_TENANT, [
        'alert90Enabled' => false,
        'alert60Enabled' => false,
        'alert30Enabled' => false,
    ]);
    app()->forgetInstance(PluginSettings::class);

    $cert = oemGateCert(['expiry_date' => now()->addDays(20)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->toBeNull()
        ->and($fresh->alert_60_sent_at)->toBeNull()
        ->and($fresh->alert_90_sent_at)->toBeNull();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->count())->toBe(0);
    Event::assertNotDispatched(TaskRequested::class);
});

// ── tenant-scoped: a false override on another tenant does not leak past it ─────

it('gates are tenant-scoped: the alert30 override applies only to the bound tenant', function () {
    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', 'ffffffff-ffff-ffff-ffff-ffffffffffff', [
        'alert30Enabled' => false,
    ]);
    app()->forgetInstance(PluginSettings::class);

    $cert = oemGateCert(['expiry_date' => now()->addDays(20)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->not->toBeNull();
    Event::assertDispatchedTimes(TaskRequested::class, 3);
});
