<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * oem_cert_alert_log — matches docker/postgres/init/01-schema.sql column-for-column.
 * Sanctioned divergence: tenant_type native pg enum → string (the RLS predicate casts
 * (tenant_type)::text, so it is enum/string agnostic). Fail-closed tenant RLS is
 * reproduced verbatim from core's enforce_real_rls (a clean external install is never
 * swept by that core migration, so skipping RLS would leave the table with no isolation).
 *
 * AlertLog has $timestamps = false, so created_at cannot be Eloquent-supplied — it keeps
 * the source NOT NULL DEFAULT now() so plain inserts succeed.
 */
return new class extends Migration
{
    private const T = 'oem_cert_alert_log';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('certification_id');
                $t->uuid('staff_id')->nullable();
                $t->text('alert_type');
                $t->uuid('task_id')->nullable();
                $t->timestampTz('sent_at')->default(DB::raw('now()'));
                $t->timestampTz('created_at')->default(DB::raw('now()'));
            });
            DB::statement('CREATE INDEX oem_cert_alert_log_cert_idx ON public.oem_cert_alert_log USING btree (certification_id)');
            DB::statement('CREATE INDEX oem_cert_alert_log_tenant_idx ON public.oem_cert_alert_log USING btree (tenant_type, tenant_id)');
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
