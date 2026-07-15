<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\SystemContext;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

class AgencyOverviewController extends Controller
{
    /**
     * Cross-rooftop compliance rollup (agency → groups → rooftops). Mirrors core
     * router.ts getAgencyOverview (620-684): resolve every child rooftop of the
     * active tenant, aggregate cert counts per rooftop + stored status in one
     * cross-tenant query, and emit one row per rooftop (rooftops with zero certs
     * still appear with zeros).
     */
    public function index(): JsonResponse
    {
        $ctx = app(TenantContext::class);

        $rooftopIds = $this->groupRooftopIds($ctx);

        if ($rooftopIds === []) {
            return ApiResponse::success(['rooftops' => []]);
        }

        $rooftopRows = DB::table('rooftops')
            ->whereIn('id', $rooftopIds)
            ->get(['id', 'display_name', 'rooftop_code']);

        // QOL DIVERGENCE (#6): genuine cross-rooftop compliance rollup read — bypass
        // fail-closed RLS. Aggregate cert counts grouped by rooftop + stored status.
        $certRows = SystemContext::runUnscoped(fn () => StaffCertification::withoutTenantScope()
            ->where('tenant_type', 'rooftop')
            ->whereIn('tenant_id', $rooftopIds)
            ->whereNull('deleted_at')
            ->groupBy('tenant_id', 'status')
            ->selectRaw('tenant_id, status, count(*) as c')
            ->get());

        /** @var array<string, array<string, int>> $statsByRooftop */
        $statsByRooftop = [];
        foreach ($certRows as $row) {
            $rid = (string) $row['tenant_id'];
            $statsByRooftop[$rid][(string) $row['status']] = (int) $row['c'];
        }

        $rooftops = [];
        foreach ($rooftopRows as $r) {
            $stats = $statsByRooftop[(string) $r->id] ?? [];

            $current = $stats['current'] ?? 0;
            $expiringSoon = $stats['expiring_soon'] ?? 0;
            $expired = $stats['expired'] ?? 0;
            $pending = $stats['pending'] ?? 0;
            $total = $current + $expiringSoon + $expired + $pending;

            $rooftops[] = [
                'rooftopId' => (string) $r->id,
                'displayName' => $r->display_name,
                'rooftopCode' => $r->rooftop_code,
                'total' => $total,
                'current' => $current,
                'expiringSoon' => $expiringSoon,
                'expired' => $expired,
                'pending' => $pending,
                'compliancePercent' => $total > 0 ? (int) round($current / $total * 100) : 0,
            ];
        }

        return ApiResponse::success(['rooftops' => $rooftops]);
    }

    /**
     * Resolve which child rooftop ids to roll up over, keyed by active tenant
     * tier (copied from gamification LeaderboardController): rooftop → the active
     * rooftop id; group → its rooftops; agency → its groups' rooftops.
     *
     * @return array<int, string>
     */
    private function groupRooftopIds(TenantContext $ctx): array
    {
        $type = $ctx->activeTenantType();
        $id = $ctx->activeTenantId();

        if ($type === 'rooftop') {
            return [$id];
        }

        if ($type === 'group') {
            return DB::table('rooftops')->where('group_id', $id)->pluck('id')->all();
        }

        if ($type === 'agency') {
            $groupIds = DB::table('groups')->where('agency_id', $id)->pluck('id')->all();

            if ($groupIds === []) {
                return [];
            }

            return DB::table('rooftops')->whereIn('group_id', $groupIds)->pluck('id')->all();
        }

        return [];
    }
}
