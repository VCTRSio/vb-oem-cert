<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Full-purge of the denormalized `staff_email` cache from
 * oem_cert_staff_certifications (v1.1.2).
 *
 * Staff work email is now resolved LIVE and PII-gated at read time via the core
 * StaffDirectory::lookup(..., includePii: true) seam (gated on staff.pii.view.rooftop),
 * so the cached column is dead — and, worse, was previously surfaced in the
 * staff-detail response with no PII gate. Drop it entirely (owner policy: full
 * purge over deprecate). Guarded with hasColumn so a fresh install (where the
 * create migration may or may not still carry the column) and a re-run are both
 * safe; down() re-adds it nullable for reversibility.
 */
return new class extends Migration
{
    private const T = 'oem_cert_staff_certifications';

    public function up(): void
    {
        if (Schema::hasTable(self::T) && Schema::hasColumn(self::T, 'staff_email')) {
            Schema::table(self::T, function (Blueprint $t) {
                $t->dropColumn('staff_email');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::T) && ! Schema::hasColumn(self::T, 'staff_email')) {
            Schema::table(self::T, function (Blueprint $t) {
                $t->text('staff_email')->nullable();
            });
        }
    }
};
