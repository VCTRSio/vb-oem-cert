<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbOemCert\Models\Requirement;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

class ComplianceReportController extends Controller
{
    /**
     * Brand-bucket compliance report (mirrors core router.ts getComplianceReport,
     * lines 517-616). Counts come from certs' stored `status` column; totalRequired
     * counts active, non-deleted requirements. Both queries honor the optional
     * `brand` filter and exclude soft-deleted rows.
     */
    public function index(Request $request): JsonResponse
    {
        $brand = $request->query('brand');

        $certQuery = StaffCertification::query()->active();
        $reqQuery = Requirement::query()
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if (is_string($brand) && $brand !== '') {
            $certQuery->where('brand', $brand);
            $reqQuery->where('brand', $brand);
        }

        $certs = $certQuery->get();
        $requirements = $reqQuery->get();

        /**
         * @var array<string, array{
         *     current: int, expiringSoon: int, expired: int, pending: int,
         *     rows: list<array<string, mixed>>, requirementCount: int
         * }> $brandMap
         */
        $brandMap = [];

        $seed = static function (array &$map, string $key): void {
            if (! isset($map[$key])) {
                $map[$key] = [
                    'current' => 0,
                    'expiringSoon' => 0,
                    'expired' => 0,
                    'pending' => 0,
                    'rows' => [],
                    'requirementCount' => 0,
                ];
            }
        };

        foreach ($requirements as $req) {
            $seed($brandMap, $req->brand);
            $brandMap[$req->brand]['requirementCount']++;
        }

        foreach ($certs as $cert) {
            $seed($brandMap, $cert->brand);

            match ($cert->status) {
                'current' => $brandMap[$cert->brand]['current']++,
                'expiring_soon' => $brandMap[$cert->brand]['expiringSoon']++,
                'expired' => $brandMap[$cert->brand]['expired']++,
                default => $brandMap[$cert->brand]['pending']++,
            };

            $brandMap[$cert->brand]['rows'][] = [
                'staffId' => $cert->staff_id !== null ? (string) $cert->staff_id : null,
                'staffName' => $cert->staff_name,
                'department' => $cert->department,
                'brand' => $cert->brand,
                'certificationName' => $cert->certification_name,
                'status' => $cert->status,
                'expiryDate' => $cert->expiry_date,
                'daysRemaining' => $cert->daysRemaining(),
            ];
        }

        $reports = [];
        foreach ($brandMap as $brandName => $bucket) {
            $total = $bucket['current'] + $bucket['expiringSoon'] + $bucket['expired'] + $bucket['pending'];

            $reports[] = [
                'brand' => $brandName,
                'totalRequired' => $bucket['requirementCount'],
                'current' => $bucket['current'],
                'expiringSoon' => $bucket['expiringSoon'],
                'expired' => $bucket['expired'],
                'pending' => $bucket['pending'],
                'compliancePercent' => $total > 0 ? (int) round($bucket['current'] / $total * 100) : 0,
                'rows' => $bucket['rows'],
            ];
        }

        usort($reports, fn (array $a, array $b) => strcmp($a['brand'], $b['brand']));

        return ApiResponse::success(['reports' => $reports]);
    }
}
