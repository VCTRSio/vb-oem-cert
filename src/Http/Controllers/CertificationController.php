<?php

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use App\Events\FeedEventRequested;
use App\Http\Controllers\Controller;
use App\Rbac\PermissionResolver;
use App\Support\ApiResponse;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\Vault\VaultDirectory;
use Vctrs\Plugins\VbOemCert\Http\Requests\StoreCertificationRequest;
use Vctrs\Plugins\VbOemCert\Http\Requests\UpdateCertificationRequest;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;
use Vctrs\Plugins\VbOemCert\Support\OemCertRelation;
use Vctrs\Plugins\VbOemCert\Support\UniqueCertification;

class CertificationController extends Controller
{
    /**
     * Compliance overview: stat cards plus the staff certification list and the
     * upcoming-expirations projection (mirrors the Next.js /dashboard/certifications
     * page). Serves the ESM Index view as an enveloped JSON payload.
     */
    public function overview(): JsonResponse
    {
        $ctx = app(TenantContext::class);

        $certifications = StaffCertification::query()
            ->active()
            ->orderByRaw('expiry_date asc nulls last')
            ->limit(200)
            ->get();

        $withStatus = $certifications->map(fn (StaffCertification $cert) => [
            'id' => $cert->id,
            'staff_id' => $cert->staff_id,
            'staff_name' => $cert->staff_name,
            'department' => $cert->department,
            'certification_name' => $cert->certification_name,
            'brand' => $cert->brand,
            'issued_date' => $cert->issued_date,
            'expiry_date' => $cert->expiry_date,
            'score' => $cert->score,
            'status' => $cert->computedStatus(),
            'days_remaining' => $cert->daysRemaining(),
            'evidence' => $this->resolveEvidence($cert->vault_document_id, $ctx),
        ]);

        // T2A-27: upcoming expirations — active, expiry-dated, stored-status
        // not-expired certs, soonest first, capped at 20, then narrowed to the
        // 90-day window. The stored `status != 'expired'` predicate lives in the
        // WHERE clause (so the LIMIT 20 sees only non-expired rows), and the
        // emitted status is the STORED column, not a recomputed value.
        // Mirrors core router.ts getOverview (lines 69-106).
        $upcomingExpirations = StaffCertification::query()
            ->active()
            ->whereNotNull('expiry_date')
            ->where('status', '!=', 'expired')
            ->orderBy('expiry_date')
            ->limit(20)
            ->get()
            ->map(fn (StaffCertification $cert) => [
                'id' => $cert->id,
                'staff_name' => $cert->staff_name,
                'certification_name' => $cert->certification_name,
                'brand' => $cert->brand,
                'expiry_date' => $cert->expiry_date,
                'days_remaining' => $cert->daysRemaining(),
                'status' => $cert->status,
            ])
            ->filter(fn (array $row) => $row['days_remaining'] !== null && $row['days_remaining'] <= 90)
            ->values();

        return ApiResponse::success([
            'certifications' => $withStatus,
            'stats' => [
                'total' => $withStatus->count(),
                'current' => $withStatus->where('status', 'current')->count(),
                'expiringSoon' => $withStatus->where('status', 'expiring_soon')->count(),
                'expired' => $withStatus->where('status', 'expired')->count(),
                'pending' => $withStatus->where('status', 'pending')->count(),
            ],
            'upcomingExpirations' => $upcomingExpirations,
        ]);
    }

    /**
     * Per-staff certification profile grouped by brand (mirrors
     * /dashboard/certifications/staff/[id]).
     */
    public function staff(string $id): JsonResponse
    {
        $ctx = app(TenantContext::class);

        $certifications = StaffCertification::query()
            ->active()
            ->where('staff_id', $id)
            ->orderBy('brand')
            ->orderByRaw('expiry_date asc nulls last')
            ->get();

        abort_if($certifications->isEmpty(), 404);

        $rows = $certifications->map(fn (StaffCertification $cert) => [
            'id' => $cert->id,
            'certification_name' => $cert->certification_name,
            'brand' => $cert->brand,
            'issued_date' => $cert->issued_date,
            'expiry_date' => $cert->expiry_date,
            'score' => $cert->score,
            'notes' => $cert->notes,
            'status' => $cert->computedStatus(),
            'days_remaining' => $cert->daysRemaining(),
            'evidence' => $this->resolveEvidence($cert->vault_document_id, $ctx),
        ]);

        /** @var StaffCertification $first */
        $first = $certifications->first();

        return ApiResponse::success([
            'staff' => [
                'id' => $id,
                'name' => $first->staff_name,
                'email' => $this->resolveStaffEmail($first->staff_id, $ctx),
                'department' => $first->department,
            ],
            'certifications' => $rows,
        ]);
    }

    /**
     * PII-free staff picker for the certification staff dropdown. Reads the
     * shared staff-hub directory (SAFE_FIELDS only), scoped to the active tenant,
     * with an optional display-name search. Mirrors core router.ts
     * listAssignableStaff (730-766).
     *
     * CROSS-PLUGIN COUPLING (extraction hardening): staff-hub stays in-tree and
     * resolves at runtime in the shared container, but a HOST that has staff-hub
     * disabled/uninstalled would otherwise fatal here. Guard the resolution so a
     * missing directory degrades gracefully to an empty assignable list — mirrors
     * how spreadsheets' VaultDocumentResolver guards the vault plugin.
     */
    public function assignableStaff(Request $request): JsonResponse
    {
        $ctx = app(TenantContext::class);

        $search = $request->query('search');
        $search = is_string($search) ? $search : null;

        if (! $this->staffDirectoryAvailable()) {
            return ApiResponse::success(['employees' => []]);
        }

        $staff = app(StaffDirectory::class)->listAssignable(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            null,
            $search,
            (int) $request->query('limit', 100),
        );

        return ApiResponse::success(['employees' => $staff]);
    }

    /**
     * Record a new OEM certification for a staff member.
     */
    public function store(StoreCertificationRequest $request): JsonResponse
    {
        $cert = UniqueCertification::write(function () use ($request) {
            $cert = StaffCertification::create([
                'staff_id' => $request->input('staffId'),
                'staff_name' => $request->input('staffName'),
                'department' => $request->input('department'),
                'brand' => $request->input('brand'),
                'certification_name' => $request->input('certificationName'),
                'requirement_id' => $request->input('requirementId'),
                'issued_date' => $request->input('issuedDate'),
                'expiry_date' => $request->input('expiryDate'),
                'score' => $request->input('score'),
                'notes' => $request->input('notes'),
                'status' => 'pending',
            ]);

            $staffId = $cert->staff_id;
            if ($staffId !== null && $staffId !== '') {
                $ctx = app(TenantContext::class);
                app(EntityReferenceService::class)->link(
                    $ctx->activeTenantType(),
                    $ctx->activeTenantId(),
                    OemCertRelation::CERT_SOURCE_TYPE,
                    (string) $cert->id,
                    OemCertRelation::STAFF_TARGET_TYPE,
                    (string) $staffId,
                    OemCertRelation::CERTIFIES,
                    $ctx->userId() !== '' ? $ctx->userId() : null,
                );
            }

            return $cert;
        });

        try {
            event(new FeedEventRequested(
                tenantType: $cert->tenant_type, tenantId: $cert->tenant_id,
                actorType: 'user', actorId: app(TenantContext::class)->userId(),
                sourceType: 'vb-oem-cert', sourceId: (string) $cert->id,
                pluginNamespace: 'vb-oem-cert', eventType: 'oem_cert.issued',
                summary: "Certification issued: {$cert->certification_name} — {$cert->staff_name}",
            ));
        } catch (\Throwable $e) {
            report($e);
        }

        return ApiResponse::success(['id' => $cert->id]);
    }

    /**
     * Manage-tier (non-admin) partial update of a certification. Only the
     * keys present in the request are applied; admin edit_* columns are not
     * stamped. If the expiryDate key is present the status is recomputed via
     * core's 30-day computeCertStatus; otherwise an explicit status is honored.
     */
    public function update(UpdateCertificationRequest $request, string $id): JsonResponse
    {
        $cert = StaffCertification::query()->findOrFail($id);
        $previousVaultDocumentId = $cert->vault_document_id;

        /** @var array<string, string> $map */
        $map = [
            'issuedDate' => 'issued_date',
            'expiryDate' => 'expiry_date',
            'score' => 'score',
            'vaultDocumentId' => 'vault_document_id',
            'notes' => 'notes',
        ];

        $updates = [];
        foreach ($map as $input => $column) {
            if ($request->has($input)) {
                $updates[$column] = $request->input($input);
            }
        }

        if ($request->has('expiryDate')) {
            $updates['status'] = $this->computeCertStatus($request->input('expiryDate'));
        } elseif ($request->has('status')) {
            $updates['status'] = $request->input('status');
        }

        $cert = DB::transaction(function () use ($cert, $updates, $request, $previousVaultDocumentId) {
            $cert->update($updates);

            if ($request->has('vaultDocumentId')) {
                $ctx = app(TenantContext::class);
                $refs = app(EntityReferenceService::class);
                $newId = $cert->vault_document_id;

                if ($previousVaultDocumentId !== null && $previousVaultDocumentId !== $newId) {
                    $refs->unlink(
                        $ctx->activeTenantType(), $ctx->activeTenantId(),
                        OemCertRelation::CERT_SOURCE_TYPE, (string) $cert->id,
                        OemCertRelation::VAULT_TARGET_TYPE, (string) $previousVaultDocumentId,
                        OemCertRelation::EVIDENCE,
                    );
                }

                if ($newId !== null && $newId !== '') {
                    $refs->link(
                        $ctx->activeTenantType(), $ctx->activeTenantId(),
                        OemCertRelation::CERT_SOURCE_TYPE, (string) $cert->id,
                        OemCertRelation::VAULT_TARGET_TYPE, (string) $newId,
                        OemCertRelation::EVIDENCE,
                        $ctx->userId() !== '' ? $ctx->userId() : null,
                    );
                }
            }

            return $cert;
        });

        return ApiResponse::success(['id' => $cert->id]);
    }

    /**
     * Manage-tier soft delete (T2A-26): keeps the audit trail of who held
     * which certification when, and leaves restore possible via the admin path.
     */
    public function destroy(string $id): JsonResponse
    {
        $cert = StaffCertification::query()->findOrFail($id);

        $cert->softDeleteWithReason(null, app(TenantContext::class)->userId());

        return ApiResponse::success(['id' => $cert->id]);
    }

    /**
     * Whether the shared staff-hub directory contract is resolvable in this host.
     * Returns false when staff-hub is not installed/booted so the assignable-staff
     * read degrades to an empty list instead of a container-resolution fatal.
     */
    private function staffDirectoryAvailable(): bool
    {
        return class_exists(StaffDirectory::class) && app()->bound(StaffDirectory::class);
    }

    /**
     * Live, PII-gated staff work email for the staff-detail view. Returns null
     * unless ALL of: the cert carries a staff_id, staff-hub is available in this
     * host, AND the caller holds staff.pii.view.rooftop. The gate is the CALLER's
     * responsibility (mirrors staff-hub EmployeeController::show / CustomerDirectory):
     * only when the ability is present do we pass includePii: true to
     * StaffDirectory::lookup, which then returns work_email (never personal_email).
     * Replaces the previously-cached, ungated staff_email column (full-purged).
     */
    private function resolveStaffEmail(?string $staffId, TenantContext $ctx): ?string
    {
        if ($staffId === null || $staffId === '' || ! $this->staffDirectoryAvailable()) {
            return null;
        }

        $canViewPii = app(PermissionResolver::class)->grants(
            $ctx->permissions(),
            'staff.pii.view.rooftop',
        );

        if (! $canViewPii) {
            return null;
        }

        $staff = app(StaffDirectory::class)->lookup(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $staffId,
            includePii: true,
        );

        $email = $staff['work_email'] ?? null;

        return is_string($email) ? $email : null;
    }

    /**
     * Whether the shared vault directory contract is resolvable in this host.
     * Mirrors staffDirectoryAvailable(): a host without vault degrades to an
     * empty picker / no enrichment instead of a container-resolution fatal.
     */
    private function vaultDirectoryAvailable(): bool
    {
        return class_exists(VaultDirectory::class) && app()->bound(VaultDirectory::class);
    }

    /**
     * PII-free picker of vault documents eligible to be linked as a certificate's
     * evidence. Reads the shared vault directory (SAFE_FIELDS only), tenant-scoped.
     */
    public function vaultDocuments(Request $request): JsonResponse
    {
        if (! $this->vaultDirectoryAvailable()) {
            return ApiResponse::success(['documents' => []]);
        }

        $ctx = app(TenantContext::class);

        $documents = app(VaultDirectory::class)->eligibleDocuments(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            (int) $request->query('limit', 100),
        );

        return ApiResponse::success(['documents' => $documents]);
    }

    /**
     * Resolve the linked vault document summary for a cert, or null when there is
     * no link or vault is unavailable. SAFE_FIELDS only (id/title/document_class/current_version).
     *
     * @return array<string, mixed>|null
     */
    private function resolveEvidence(?string $vaultDocumentId, TenantContext $ctx): ?array
    {
        if ($vaultDocumentId === null || $vaultDocumentId === '' || ! $this->vaultDirectoryAvailable()) {
            return null;
        }

        return app(VaultDirectory::class)->lookup(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $vaultDocumentId,
        );
    }

    /**
     * Certification status from an expiry date (YYYY-MM-DD), mirroring core's
     * 30-day computeCertStatus. Distinct from StaffCertification::computedStatus()
     * which uses a 90-day window for the read/overview path.
     */
    private function computeCertStatus(?string $expiryDate): string
    {
        if (empty($expiryDate)) {
            return 'pending';
        }

        $diffDays = (int) now()->startOfDay()->diffInDays(
            Carbon::parse($expiryDate)->startOfDay(),
            false,
        );

        if ($diffDays < 0) {
            return 'expired';
        }

        if ($diffDays <= 30) {
            return 'expiring_soon';
        }

        return 'current';
    }
}
