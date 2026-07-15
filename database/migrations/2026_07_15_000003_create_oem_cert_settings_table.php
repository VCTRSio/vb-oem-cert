<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * oem_cert_settings — matches docker/postgres/init/01-schema.sql column-for-column.
 * Sanctioned divergence: tenant_type native pg enum → string (the RLS predicate casts
 * (tenant_type)::text). Fail-closed tenant RLS reproduced verbatim from enforce_real_rls.
 *
 * This table has no Eloquent model in the PHP port (per-tenant settings resolve through
 * PluginSettings/plugin_namespaces), so created_at/updated_at keep the source NOT NULL
 * DEFAULT now(); it is created for schema parity with the reference.
 */
return new class extends Migration
{
    private const T = 'oem_cert_settings';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->boolean('alert_90_enabled')->default(true);
                $t->boolean('alert_60_enabled')->default(true);
                $t->boolean('alert_30_enabled')->default(true);
                $t->boolean('escalation_enabled')->default(true);
                $t->jsonb('hr_manager_json')->default(DB::raw("'[]'::jsonb"));
                $t->timestampTz('created_at')->default(DB::raw('now()'));
                $t->timestampTz('updated_at')->default(DB::raw('now()'));
            });
            DB::statement('CREATE UNIQUE INDEX oem_cert_settings_tenant_unique ON public.oem_cert_settings USING btree (tenant_type, tenant_id)');
        }
        $this->applyRls();
    }

    private function applyRls(): void
    {
        $t = self::T;
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;
        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);
    }

    public function down(): void
    {
        $t = self::T;
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists(self::T);
    }
};
