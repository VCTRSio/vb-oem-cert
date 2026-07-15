<?php

use App\Plugins\PluginSettings;
use App\Support\TenantContext;

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    // Install+boot so PluginManager::manifest('vb-oem-cert') resolves — the
    // settings cascade reads the admin-field defaults + validates overrides
    // through the manifest.
    ocInstallForTest();
});

it('resolves vb-oem-cert settings defaults from the manifest', function () {
    app()->instance(TenantContext::class, new TenantContext('u', 'rooftop', PLUGIN_TEST_TENANT, ''));

    $s = app(PluginSettings::class)->resolve('vb-oem-cert');

    expect($s['alert90Enabled'])->toBeTrue()
        ->and($s['alert60Enabled'])->toBeTrue()
        ->and($s['alert30Enabled'])->toBeTrue()
        ->and($s['escalationEnabled'])->toBeTrue();
});

it('a rooftop_owner saves vb-oem-cert settings through the generic router into the cascade', function () {
    $u = pluginTestUser('rooftop_owner');

    $this->actingAs($u)->put('/dashboard/plugins/vb-oem-cert/settings', [
        'settings' => ['alert90Enabled' => false, 'escalationEnabled' => false],
    ])->assertRedirect();

    app()->forgetInstance(PluginSettings::class);
    app()->instance(TenantContext::class, new TenantContext($u->id, 'rooftop', PLUGIN_TEST_TENANT, ''));
    $s = app(PluginSettings::class)->resolve('vb-oem-cert');

    expect($s['alert90Enabled'])->toBeFalse()
        ->and($s['escalationEnabled'])->toBeFalse()
        ->and($s['alert60Enabled'])->toBeTrue()
        ->and($s['alert30Enabled'])->toBeTrue();
});

it('resolve reflects a setOverride for vb-oem-cert settings', function () {
    app()->instance(TenantContext::class, new TenantContext('u', 'rooftop', PLUGIN_TEST_TENANT, ''));

    app(PluginSettings::class)->setOverride('vb-oem-cert', 'rooftop', PLUGIN_TEST_TENANT, [
        'alert30Enabled' => false,
        'escalationEnabled' => false,
    ]);

    app()->forgetInstance(PluginSettings::class);
    app()->instance(TenantContext::class, new TenantContext('u', 'rooftop', PLUGIN_TEST_TENANT, ''));

    $s = app(PluginSettings::class)->resolve('vb-oem-cert');

    expect($s['alert30Enabled'])->toBeFalse()
        ->and($s['escalationEnabled'])->toBeFalse();
});
