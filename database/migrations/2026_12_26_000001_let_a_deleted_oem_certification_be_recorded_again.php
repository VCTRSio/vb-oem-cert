<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The unique index also covered soft-deleted rows, so a certification deleted by mistake could
 * never be recorded again. It now covers active rows only. Every existing row satisfies the
 * looser rule. down() is a no-op: the old index could not be rebuilt once a certification has
 * been recorded again, and older plugin versions work with this one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS public.oem_cert_staff_certs_staff_brand_cert_unique');
        DB::statement('CREATE UNIQUE INDEX oem_cert_staff_certs_staff_brand_cert_unique ON public.oem_cert_staff_certifications USING btree (tenant_type, tenant_id, staff_id, brand, certification_name) WHERE staff_id IS NOT NULL AND deleted_at IS NULL');
    }

    public function down(): void {}
};
