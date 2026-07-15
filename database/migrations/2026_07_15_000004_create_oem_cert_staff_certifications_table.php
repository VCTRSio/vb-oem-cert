<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * oem_cert_staff_certifications — matches docker/postgres/init/01-schema.sql column-for-column.
 * Sanctioned divergence: tenant_type native pg enum → string (the RLS predicate casts
 * (tenant_type)::text). Fail-closed tenant RLS reproduced verbatim from enforce_real_rls.
 *
 * MIS-NAMED-POLICY FIX: the baseline 01-schema.sql carries TWO policies on this table —
 * the canonical `oem_cert_staff_certifications_tenant_isolation` AND a mis-named duplicate
 * `oem_cert_staff_certs_tenant_isolation` (both fail-OPEN). applyRls() drops BOTH by name
 * and installs the single canonical fail-closed policy, so the mis-named duplicate can never
 * survive to re-open a hole (core's enforce_real_rls does the same drop-all sweep in-tree).
 */
return new class extends Migration
{
    private const T = 'oem_cert_staff_certifications';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('requirement_id')->nullable();
                $t->uuid('staff_id')->nullable();
                $t->text('staff_name');
                $t->text('staff_email')->nullable();
                $t->text('department')->nullable();
                $t->text('certification_name');
                $t->text('brand');
                $t->text('issued_date')->nullable();
                $t->text('expiry_date')->nullable();
                $t->integer('score')->nullable();
                $t->text('status')->default('pending');
                $t->uuid('vault_document_id')->nullable();
                $t->text('notes')->nullable();
                $t->timestampTz('alert_90_sent_at')->nullable();
                $t->timestampTz('alert_60_sent_at')->nullable();
                $t->timestampTz('alert_30_sent_at')->nullable();
                $t->timestampTz('escalated_at')->nullable();
                $t->timestamps(); // created_at/updated_at supplied by Eloquent
                $t->timestampTz('deleted_at')->nullable();
                $t->uuid('deleted_by_id')->nullable();
                $t->text('delete_reason')->nullable();
                $t->timestampTz('edited_at')->nullable();
                $t->uuid('edited_by_id')->nullable();
                $t->integer('edit_count')->default(0);
            });
            DB::statement('CREATE INDEX oem_cert_staff_certs_brand_idx ON public.oem_cert_staff_certifications USING btree (brand)');
            DB::statement('CREATE INDEX oem_cert_staff_certs_expiry_idx ON public.oem_cert_staff_certifications USING btree (expiry_date)');
            DB::statement('CREATE INDEX oem_cert_staff_certs_staff_idx ON public.oem_cert_staff_certifications USING btree (staff_id)');
            DB::statement('CREATE INDEX oem_cert_staff_certs_status_idx ON public.oem_cert_staff_certifications USING btree (status)');
            DB::statement('CREATE INDEX oem_cert_staff_certs_tenant_idx ON public.oem_cert_staff_certifications USING btree (tenant_type, tenant_id)');
            DB::statement('CREATE UNIQUE INDEX oem_cert_staff_certs_staff_brand_cert_unique ON public.oem_cert_staff_certifications USING btree (tenant_type, tenant_id, staff_id, brand, certification_name) WHERE staff_id IS NOT NULL');
            DB::statement('CREATE INDEX idx_oem_cert_staff_certifications_active ON public.oem_cert_staff_certifications USING btree (tenant_type, tenant_id) WHERE deleted_at IS NULL');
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
        // Drop BOTH the canonical policy and the mis-named baseline duplicate before
        // installing the single canonical fail-closed policy.
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("DROP POLICY IF EXISTS oem_cert_staff_certs_tenant_isolation ON public.{$t};");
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
