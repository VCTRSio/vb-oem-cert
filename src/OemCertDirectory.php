<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert;

use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

/**
 * Sanctioned cross-plugin read seam for oem-cert. Lets sibling plugins treat
 * certification as a linkable fact without importing the model. Array-returning,
 * explicitly tenant-scoped, PII-free (no staff name/email). Mirrors the
 * StaffDirectory / InventoryDirectory conventions.
 */
class OemCertDirectory
{
    /** PII-free projection returned by certificationsFor(). */
    public const SAFE_FIELDS = ['id', 'brand', 'certification_name', 'status', 'expiry_date', 'requirement_id'];

    /**
     * Whether the staff member holds at least one current (non-expired,
     * non-deleted) certification, optionally filtered to a brand.
     */
    public function isCertified(string $tenantType, string $tenantId, string $staffId, ?string $brand = null): bool
    {
        return StaffCertification::withoutTenantScope()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->active()
            ->where('staff_id', $staffId)
            ->where('status', 'current')
            ->when($brand !== null, fn ($q) => $q->where('brand', $brand))
            ->exists();
    }

    /**
     * PII-free list of the staff member's non-deleted certifications.
     *
     * @return list<array<string, mixed>>
     */
    public function certificationsFor(string $tenantType, string $tenantId, string $staffId): array
    {
        return StaffCertification::withoutTenantScope()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->active()
            ->where('staff_id', $staffId)
            ->orderBy('brand')
            // Defense in depth: project the PII-free columns at the SQL layer so PII
            // (staff_name/staff_email/department/notes) never enters memory. Every
            // SAFE_FIELDS entry maps 1:1 to a real column on this table.
            ->select(self::SAFE_FIELDS)
            ->get()
            ->map(fn (StaffCertification $c) => $c->only(self::SAFE_FIELDS))
            ->all();
    }
}
