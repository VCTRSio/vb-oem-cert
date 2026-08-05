<?php

declare(strict_types=1);

/**
 * The plugin's authored migrations create all four oem_cert tables (idempotently
 * against the baseline dump) and reproduce fail-closed tenant RLS on each —
 * ENABLE + a single `<t>_tenant_isolation` policy + FORCE. Also proves the
 * mis-named-policy fix: a baseline duplicate `oem_cert_staff_certs_tenant_isolation`
 * is dropped, leaving only the canonical policy name.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/oc_bootstrap.php';

const OC_TABLES = [
    'oem_cert_alert_log',
    'oem_cert_requirements',
    'oem_cert_settings',
    'oem_cert_staff_certifications',
];

/** @return list<string> policy names on a table */
function ocPolicies(string $table): array
{
    return DB::table('pg_policies')
        ->where('schemaname', 'public')
        ->where('tablename', $table)
        ->pluck('policyname')
        ->all();
}

function ocRelFlags(string $table): object
{
    return DB::selectOne(
        'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass',
        ["public.{$table}"],
    );
}

it('creates all four oem_cert tables (idempotent against the baseline)', function () {
    ocRunMigrations();

    foreach (OC_TABLES as $t) {
        expect(Schema::hasTable($t))->toBeTrue("table {$t} should exist");
    }
});

it('reproduces fail-closed RLS (enable + force + canonical policy) on every table', function () {
    ocRunMigrations();

    foreach (OC_TABLES as $t) {
        $flags = ocRelFlags($t);
        expect((bool) $flags->relrowsecurity)->toBeTrue("{$t} should have RLS enabled");
        expect((bool) $flags->relforcerowsecurity)->toBeTrue("{$t} should FORCE RLS");
        expect(ocPolicies($t))->toContain("{$t}_tenant_isolation");
    }
});

it('drops the mis-named oem_cert_staff_certs_tenant_isolation baseline policy', function () {
    $t = 'oem_cert_staff_certifications';

    // Create the table first: since oem-cert was extracted and core-removed, the
    // harness core baseline no longer ships this table, so the plugin's own
    // migration is what creates it. applyRls() runs on every up() pass (it is not
    // guarded by the table-existence short-circuit), so a second pass reconciles.
    ocRunMigrations();

    // Simulate the baseline duplicate: a mis-named fail-open policy alongside the
    // canonical one, to prove the plugin migration removes it deterministically.
    DB::unprepared("DROP POLICY IF EXISTS oem_cert_staff_certs_tenant_isolation ON public.{$t};");
    DB::unprepared("CREATE POLICY oem_cert_staff_certs_tenant_isolation ON public.{$t} USING (true);");
    expect(ocPolicies($t))->toContain('oem_cert_staff_certs_tenant_isolation');

    ocRunMigrations();

    $policies = ocPolicies($t);
    expect($policies)->not->toContain('oem_cert_staff_certs_tenant_isolation')
        ->and($policies)->toContain('oem_cert_staff_certifications_tenant_isolation');
});
