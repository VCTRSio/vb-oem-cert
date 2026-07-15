<?php

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbOemCert\Jobs\CertExpiryAlertJob;
use Vctrs\Plugins\VbOemCert\Jobs\ExpiryCheckJob;
use Vctrs\Plugins\VbOemCert\Models\AlertLog;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

/**
 * Seed a certification pinned to the plugin test tenant (rooftop).
 *
 * @param  array<string, mixed>  $overrides
 */
function oemExpiryCert(array $overrides = []): StaffCertification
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
    ocRunMigrations();
    config(['queue.default' => 'sync']);
});

// ── (a) past-expiry cert -> expired + feed event ───────────────────────────────

it('marks a past-expiry cert expired and emits an oem_cert.expired feed event', function () {
    $cert = oemExpiryCert([
        'expiry_date' => now()->subDays(5)->format('Y-m-d'),
        'status' => 'current',
    ]);

    Event::fake([FeedEventRequested::class, TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    expect(StaffCertification::withoutTenantScope()->find($cert->id)->status)->toBe('expired');

    Event::assertDispatched(FeedEventRequested::class, function (FeedEventRequested $e) use ($cert) {
        return $e->eventType === 'oem_cert.expired'
            && $e->sourceId === (string) $cert->id
            && $e->actorType === 'system'
            && $e->actorId === TenantContext::SYSTEM_ACTOR
            && $e->pluginNamespace === 'vb-oem-cert';
    });
    // A past-expiry cert with no HR managers must not spawn any alert/escalation task.
    Event::assertNotDispatched(TaskRequested::class);
});

// ── (b) 20-day cert (stamps null) -> expiring_soon + 30/60/90 all fire ─────────

it('fires 30+60+90 alerts for a 20-day cert and writes three logs + stamps + tasks', function () {
    $cert = oemExpiryCert([
        'expiry_date' => now()->addDays(20)->format('Y-m-d'),
        'status' => 'current',
    ]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->status)->toBe('expiring_soon')
        ->and($fresh->alert_30_sent_at)->not->toBeNull()
        ->and($fresh->alert_60_sent_at)->not->toBeNull()
        ->and($fresh->alert_90_sent_at)->not->toBeNull();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->count())->toBe(3);

    $priorities = [];
    Event::assertDispatched(TaskRequested::class, function (TaskRequested $e) use (&$priorities) {
        $priorities[] = $e->priority;

        return true;
    });
    sort($priorities);
    expect($priorities)->toBe(['high', 'normal', 'urgent']);
});

// ── (c) 45-day cert -> 60+90 only, no 30 ──────────────────────────────────────

it('fires only 60+90 for a 45-day cert and leaves alert_30_sent_at null', function () {
    $cert = oemExpiryCert([
        'expiry_date' => now()->addDays(45)->format('Y-m-d'),
        'status' => 'current',
    ]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->toBeNull()
        ->and($fresh->alert_60_sent_at)->not->toBeNull()
        ->and($fresh->alert_90_sent_at)->not->toBeNull();

    $types = AlertLog::withoutTenantScope()->where('certification_id', $cert->id)
        ->pluck('alert_type')->sort()->values()->all();
    expect($types)->toBe(['60_day', '90_day']);
});

// ── (d) 200-day cert -> no alerts ─────────────────────────────────────────────

it('fires no alerts for a 200-day cert', function () {
    $cert = oemExpiryCert([
        'expiry_date' => now()->addDays(200)->format('Y-m-d'),
        'status' => 'current',
    ]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->toBeNull()
        ->and($fresh->alert_60_sent_at)->toBeNull()
        ->and($fresh->alert_90_sent_at)->toBeNull();
    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->count())->toBe(0);
});

// ── (e) idempotency: second run fires nothing new ─────────────────────────────

it('is idempotent: a second run after stamping fires no new alerts, logs or tasks', function () {
    $cert = oemExpiryCert([
        'expiry_date' => now()->addDays(20)->format('Y-m-d'),
        'status' => 'current',
    ]);

    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();
    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->count())->toBe(3);
    Event::assertDispatchedTimes(TaskRequested::class, 3);

    // Second run: all stamps set -> zero new alerts, logs or tasks.
    Event::fake([TaskRequested::class]);

    (new ExpiryCheckJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    expect(AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->count())->toBe(3);
    Event::assertNotDispatched(TaskRequested::class);
});

// ── CertExpiryAlertJob unit-level: single stamp + one log + graded task ────────

it('stamps only alert_30_sent_at, logs once and fires an urgent task for a 30_day alert', function () {
    $cert = oemExpiryCert(['expiry_date' => now()->addDays(15)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);

    (new CertExpiryAlertJob('rooftop', PLUGIN_TEST_TENANT, $cert->id, '30_day', 15))->handle();

    $fresh = StaffCertification::withoutTenantScope()->find($cert->id);
    expect($fresh->alert_30_sent_at)->not->toBeNull()
        ->and($fresh->alert_60_sent_at)->toBeNull()
        ->and($fresh->alert_90_sent_at)->toBeNull();

    $logs = AlertLog::withoutTenantScope()->where('certification_id', $cert->id)->get();
    expect($logs)->toHaveCount(1)
        ->and($logs->first()->alert_type)->toBe('30_day')
        ->and($logs->first()->staff_id)->toBe('99999999-9999-9999-9999-999999999999');

    Event::assertDispatched(TaskRequested::class, function (TaskRequested $e) use ($cert) {
        return $e->priority === 'urgent'
            && $e->pluginNamespace === 'vb-oem-cert'
            && $e->requestedBy === TenantContext::SYSTEM_ACTOR
            && str_contains($e->title, 'expires in 15 days')
            && str_contains($e->title, '[Toyota]')
            && str_contains($e->title, 'Master Certified')
            && str_contains($e->title, 'Jane Tech')
            && $e->tenantId === (string) $cert->tenant_id;
    });
});

it('grades priority high for 60_day and normal for 90_day', function () {
    $cert = oemExpiryCert(['expiry_date' => now()->addDays(55)->format('Y-m-d')]);

    Event::fake([TaskRequested::class]);
    (new CertExpiryAlertJob('rooftop', PLUGIN_TEST_TENANT, $cert->id, '60_day', 55))->handle();
    Event::assertDispatched(TaskRequested::class, fn (TaskRequested $e) => $e->priority === 'high');

    Event::fake([TaskRequested::class]);
    (new CertExpiryAlertJob('rooftop', PLUGIN_TEST_TENANT, $cert->id, '90_day', 85))->handle();
    Event::assertDispatched(TaskRequested::class, fn (TaskRequested $e) => $e->priority === 'normal');
});
