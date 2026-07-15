<?php

declare(strict_types=1);

/**
 * Cross-tenant isolation proof on the plugin's OWN table, enforced by Postgres
 * FORCE ROW LEVEL SECURITY as the non-superuser app_user (pgsql_app) — NOT by the
 * Eloquent tenant scope.
 *
 * The DDL + seed run on `pgsql_ddl` — a clone of the pgsql (superuser) config that
 * DatabaseTransactions never wraps, hence autocommits: the rows are committed and
 * visible to the SEPARATE app_user session, and no DDL lock is held. The superuser
 * bypasses RLS, so it can seed both tenants. The read strips TenantScope, so the
 * ONLY thing that can hide tenant B's row is the database policy keyed off
 * app.tenant_id. A committed bypass-sanity count of 2 first proves both rows exist
 * and WOULD be returned if RLS were not enforcing.
 */

use App\Support\Rls\TenantGuc;
use App\Support\Scopes\TenantScope;
use App\Support\SystemContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

require_once __DIR__.'/oc_bootstrap.php';

afterEach(fn () => TenantGuc::clear());

it('enforces cross-tenant isolation on oem_cert_staff_certifications under app_user FORCE RLS', function () {
    // A committed, unwrapped owner (superuser) connection for the plugin DDL + seed.
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    DB::purge('pgsql_ddl');

    $a = (string) Str::uuid();
    $b = (string) Str::uuid();

    $seedRow = fn (string $tid): array => [
        'id' => (string) Str::uuid(),
        'tenant_type' => 'rooftop',
        'tenant_id' => $tid,
        'staff_name' => 'Isolation Staffer',
        'certification_name' => 'Isolation Cert',
        'brand' => 'Toyota',
        'status' => 'current',
        'created_at' => now(),
        'updated_at' => now(),
    ];

    $priorDefault = config('database.default');

    try {
        // Drop the baseline tables on the committed clone first, so ocRunMigrations
        // CREATES them fresh — this proves the plugin's OWN migration DDL + RLS
        // (fail-closed policy, FORCE, app_user grants), not core's baseline sweep.
        foreach (['oem_cert_staff_certifications', 'oem_cert_alert_log', 'oem_cert_requirements', 'oem_cert_settings'] as $drop) {
            DB::connection('pgsql_ddl')->statement("DROP TABLE IF EXISTS {$drop} CASCADE");
        }

        // Run the plugin migrations on the committed clone: creates the four tables
        // with the fail-closed policy, FORCE RLS, and app_user grants.
        config(['database.default' => 'pgsql_ddl']);
        DB::purge('pgsql_ddl');
        ocRunMigrations();

        // Seed one row per tenant (superuser bypasses RLS) — committed, so the
        // separate app_user session can see them.
        DB::connection('pgsql_ddl')->table('oem_cert_staff_certifications')->insert([$seedRow($a), $seedRow($b)]);

        // Sanity / anti-false-pass: both rows are really there and visible absent RLS.
        $committed = DB::connection('pgsql_ddl')->table('oem_cert_staff_certifications')
            ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all();
        expect($committed)->toHaveCount(2);

        // Read as tenant A on the app_user connection. TenantScope is removed, so the
        // ONLY surviving filter is Postgres FORCE RLS keyed off the app.tenant_id GUC.
        config(['database.default' => 'pgsql_app']);
        DB::purge('pgsql_app');

        $seen = SystemContext::runAsTenant('rooftop', $a, fn () => StaffCertification::on('pgsql_app')
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('tenant_id', [$a, $b])
            ->pluck('tenant_id')->all());

        expect($seen)->toHaveCount(1);   // exactly one row visible…
        expect($seen)->each->toBe($a);   // …and it is tenant A — B invisible under app_user RLS
    } finally {
        TenantGuc::clear();
        DB::connection('pgsql_ddl')->statement('DROP TABLE IF EXISTS oem_cert_staff_certifications CASCADE');
        DB::connection('pgsql_ddl')->statement('DROP TABLE IF EXISTS oem_cert_alert_log CASCADE');
        DB::connection('pgsql_ddl')->statement('DROP TABLE IF EXISTS oem_cert_requirements CASCADE');
        DB::connection('pgsql_ddl')->statement('DROP TABLE IF EXISTS oem_cert_settings CASCADE');
        config(['database.default' => $priorDefault]);
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});
