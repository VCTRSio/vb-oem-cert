<?php

declare(strict_types=1);

/**
 * THE proof: the shipping OEM Certifications plugin, packaged and SIGNED with the
 * real VCTRS first-party key, installs into the app, boots its server code, serves
 * an enveloped JSON route over HTTP, and creates its four-table schema.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code
 * plugins that never boot in a web request → routes 404). The plugin tree is
 * mounted read-only at env OC_SRC; the keypair comes from env OC_PRIV / OC_PUB —
 * never hardcoded, never committed.
 */

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-oem-cert'));
});

it('installs the signed vb-oem-cert, boots it, serves an enveloped route, and creates its four-table schema', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('OC_PRIV'))->not->toBeFalse();
    expect(is_dir(ocSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = ocBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    ocInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-oem-cert')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-oem-cert'))->toBeTrue();

    // Migrations ran: all four oem_cert tables exist.
    expect(Schema::hasTable('oem_cert_alert_log'))->toBeTrue();
    expect(Schema::hasTable('oem_cert_requirements'))->toBeTrue();
    expect(Schema::hasTable('oem_cert_settings'))->toBeTrue();
    expect(Schema::hasTable('oem_cert_staff_certifications'))->toBeTrue();

    // A session-authed enveloped read route resolves (200 + {status:success}),
    // proving src/routes.php loaded — NOT the 404 the vb-native spike caught.
    $this->actingAs($user)
        ->getJson('/api/v1/oem-cert/overview')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.stats.total', 0);

    // A widget resolver over the installed table works (proves the model + table).
    StaffCertification::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'staff_name' => 'Boot Staffer',
        'certification_name' => 'Boot Cert',
        'brand' => 'Toyota',
        'status' => 'current',
    ]);

    $this->actingAs($user)
        ->getJson('/api/v1/widgets/oem_cert.totalCertifications')
        ->assertOk()
        ->assertJsonPath('data.payload.value', 1);
});
