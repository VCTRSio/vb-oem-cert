<?php

use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbOemCert\Jobs\ExpiryCheckJob;
use Vctrs\Plugins\VbOemCert\Models\AlertLog;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

/**
 * QOL DIVERGENCE coverage: manager escalation. An EXPIRED cert with
 * escalationEnabled true and escalated_at still null is escalated exactly once —
 * escalated_at is stamped (the idempotency guard), one alert_type='escalation'
 * AlertLog row is written, and one high-priority TaskRequested is fired to each HR
 * manager in the hrManagerJson setting.
 *
 * Requires the manifest to be discoverable (setOverride/resolve read admin-field
 * defs through it), so each test installs+boots the plugin first.
 *
 * @param  array<string, mixed>  $overrides
 */
function oemEscCert(array $overrides = []): StaffCertification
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

function setHrManagers(string $tenantId, array $ids): void
{
    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', $tenantId, [
        'hrManagerJson' => $ids,
    ]);
    app()->forgetInstance(PluginSettings::class);
}

beforeEach(function () {
    ocInstallForTest();
    config(['queue.default' => 'sync']);
});

// ── happy path: expired cert + one HR manager -> stamp + escalation log + one high task ──

it('escalates an expired cert: stamps escalated_at, logs escalation, fires a high task to the HR manager', function () {
    $hr = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    setHrManagers(PLUGIN_TEST_TENANT, [$hr]);

    $cert = oemEscCert(['expiry_date' => now()->subDays(3)->format('Y-m-d'), 'status' => 'current']);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->status)->toBe('expired')
        ->and($fresh->escalated_at)->not->toBeNull();

    $logs = AlertLog::withoutTenantScope()
        ->where('certification_id', $cert->id)
        ->where('alert_type', 'escalation')
        ->get();
    expect($logs)->toHaveCount(1)
        ->and($logs->first()->staff_id)->toBe('99999999-9999-9999-9999-999999999999');

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    Event::assertDispatched(TaskRequested::class, function (TaskRequested $e) use ($cert, $hr) {
        return $e->priority === 'high'
            && $e->pluginNamespace === 'vb-oem-cert'
            && $e->requestedBy === TenantContext::SYSTEM_ACTOR
            && $e->assignedTo === $hr
            && $e->tenantId === (string) $cert->tenant_id
            && str_contains($e->title, 'Master Certified')
            && str_contains($e->title, 'Jane Tech');
    });
});

// ── multiple HR managers -> one task per manager ───────────────────────────────

it('fires one high-priority task per HR manager when hrManagerJson has several ids', function () {
    $a = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    $b = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
    setHrManagers(PLUGIN_TEST_TENANT, [$a, $b]);

    $cert = oemEscCert(['expiry_date' => now()->subDays(1)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->where('alert_type', 'escalation')->count())->toBe(1);

    $assignees = [];
    Event::assertDispatched(TaskRequested::class, function (TaskRequested $e) use (&$assignees) {
        $assignees[] = $e->assignedTo;

        return $e->priority === 'high';
    });
    sort($assignees);
    expect($assignees)->toBe([$a, $b]);
});

// ── idempotency: a second run does not re-escalate ─────────────────────────────

it('is idempotent: a second run after escalating does not re-escalate', function () {
    setHrManagers(PLUGIN_TEST_TENANT, ['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa']);

    $cert = oemEscCert(['expiry_date' => now()->subDays(2)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);
    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $first = StaffCertification::withoutTenantScope()->find($cert->id)->escalated_at;
    expect($first)->not->toBeNull();
    Event::assertDispatchedTimes(TaskRequested::class, 1);

    Event::fake([TaskRequested::class]);
    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->where('alert_type', 'escalation')->count())->toBe(1);
    Event::assertNotDispatched(TaskRequested::class);
});

// ── escalationEnabled=false -> no escalation ───────────────────────────────────

it('does not escalate when escalationEnabled is false', function () {
    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', PLUGIN_TEST_TENANT, [
        'escalationEnabled' => false,
        'hrManagerJson' => ['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'],
    ]);
    app()->forgetInstance(PluginSettings::class);

    $cert = oemEscCert(['expiry_date' => now()->subDays(3)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->escalated_at)->toBeNull();
    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->where('alert_type', 'escalation')->count())->toBe(0);
    Event::assertNotDispatched(TaskRequested::class);
});

// ── non-expired cert -> no escalation ──────────────────────────────────────────

it('does not escalate a cert that is not yet expired', function () {
    setHrManagers(PLUGIN_TEST_TENANT, ['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa']);

    $cert = oemEscCert(['expiry_date' => now()->addDays(10)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->escalated_at)->toBeNull();
    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->where('alert_type', 'escalation')->count())->toBe(0);
});

// ── empty hrManagerJson -> stamp + log but no task ─────────────────────────────

it('stamps escalated_at and logs the escalation but fires no task when hrManagerJson is empty', function () {
    $cert = oemEscCert(['expiry_date' => now()->subDays(4)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->status)->toBe('expired')
        ->and($fresh->escalated_at)->not->toBeNull();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->where('alert_type', 'escalation')->count())->toBe(1);
    Event::assertNotDispatched(TaskRequested::class);
});

// ── tenant-scoped: an hrManagerJson override on another tenant does not apply ───

it('escalation targeting is tenant-scoped: another tenant\'s hrManagerJson does not leak in', function () {
    setHrManagers('ffffffff-ffff-ffff-ffff-ffffffffffff', ['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa']);

    $cert = oemEscCert(['expiry_date' => now()->subDays(3)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->escalated_at)->not->toBeNull();
    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->where('alert_type', 'escalation')->count())->toBe(1);
    Event::assertNotDispatched(TaskRequested::class);
});
