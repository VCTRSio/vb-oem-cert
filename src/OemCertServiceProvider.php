<?php

namespace Vctrs\Plugins\VbOemCert;

use App\Audit\AuditableRegistry;
use App\Plugins\Contracts\PluginModule;
use App\Plugins\Contracts\ProvidesScheduledTasks;
use App\Plugins\PluginManifest;
use App\Plugins\Scheduling\PluginScheduledJob;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbOemCert\Models\Requirement;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

class OemCertServiceProvider implements PluginModule, ProvidesScheduledTasks
{
    /** Human labels for the raw certification status enum (mirrors core widgets.ts). */
    private const STATUS_LABELS = [
        'current' => 'Current',
        'pending' => 'Pending',
        'expiring_soon' => 'Expiring Soon',
        'expired' => 'Expired',
    ];

    /** Severity-graded slice colors per status (mirrors core widgets.ts). */
    private const STATUS_COLORS = [
        'current' => '#22c55e',
        'pending' => '#3b82f6',
        'expiring_soon' => '#f59e0b',
        'expired' => '#ef4444',
    ];

    /** @var array<int, string> */
    private const MONTH_NAMES = [
        'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
        'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
    ];

    public function __construct(private readonly PluginManifest $manifest, private readonly string $dir) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        AuditableRegistry::register(StaffCertification::class);
        AuditableRegistry::register(Requirement::class);
        app()->singleton(OemCertDirectory::class);
        Route::group([], $this->dir.'/src/routes.php');
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [
            // Total staff certifications for the tenant, no status filter (core widgets.ts totalCertifications).
            'oem_cert.totalCertifications' => [
                'oem_cert.view.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Total Certifications',
                        'value' => StaffCertification::query()->active()->count(),
                    ],
                ],
            ],
            // Percentage of certifications in raw 'current' status vs total (core widgets.ts complianceRate).
            'oem_cert.complianceRate' => [
                'oem_cert.view.rooftop',
                function () {
                    $total = StaffCertification::query()->active()->count();
                    $current = StaffCertification::query()->active()->where('status', 'current')->count();

                    return [
                        'type' => 'metric',
                        'payload' => [
                            'label' => 'Compliance Rate',
                            'value' => $total > 0 ? (int) round($current / $total * 100) : 0,
                            'unit' => '%',
                        ],
                    ];
                },
            ],
            // Donut of certifications grouped by raw status, severity-graded (core widgets.ts byStatus).
            'oem_cert.byStatus' => [
                'oem_cert.view.rooftop',
                fn () => [
                    'type' => 'chart',
                    'payload' => [
                        'label' => 'Certifications by Status',
                        'data' => StaffCertification::query()->active()
                            ->selectRaw('status, count(*) as value')->groupBy('status')
                            ->toBase()->get()
                            ->map(fn (object $r) => [
                                'label' => self::STATUS_LABELS[$r->status] ?? (string) $r->status,
                                'value' => (int) $r->value,
                                'color' => self::STATUS_COLORS[$r->status] ?? '#64748b',
                            ])->all(),
                    ],
                ],
            ],
            // Five soonest-to-expire certs within the next 60 days, ordered by expiry (core widgets.ts expiringSoon).
            'oem_cert.expiringSoon' => [
                'oem_cert.view.rooftop',
                fn () => [
                    'type' => 'list',
                    'payload' => [
                        'label' => 'Expiring Soon',
                        // expiry_date is a text column (YYYY-MM-DD) — lexicographic range == chronological.
                        'rows' => StaffCertification::query()->active()
                            ->whereNotNull('expiry_date')
                            ->where('expiry_date', '>=', now()->format('Y-m-d'))
                            ->where('expiry_date', '<=', now()->addDays(60)->format('Y-m-d'))
                            ->orderBy('expiry_date')
                            ->limit(5)->get()
                            ->map(fn (StaffCertification $c) => [
                                'label' => $c->certification_name.' — '.$c->staff_name,
                                'sublabel' => $c->brand,
                                'value' => self::formatExpiry($c->expiry_date),
                                'href' => '/dashboard/plugins/vb-oem-cert/view',
                            ])->all(),
                    ],
                ],
            ],
        ];
    }

    /** Format a 'YYYY-MM-DD' date string into 'Expires Mon DD' (mirrors core widgets.ts). */
    private static function formatExpiry(?string $dateStr): string
    {
        if (empty($dateStr)) {
            return 'No expiry';
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $dateStr, $m)) {
            return 'Expires '.$dateStr;
        }

        $month = (int) $m[2];
        $day = (int) $m[3];

        if ($month < 1 || $month > 12) {
            return 'Expires '.$dateStr;
        }

        return 'Expires '.self::MONTH_NAMES[$month - 1].' '.$day;
    }

    public function permissions(): array
    {
        return [];
    }

    /**
     * @return array<int, array{key: string, cron: string, perTenant: bool, job: class-string<PluginScheduledJob>}>
     */
    public function scheduledTasks(): array
    {
        return [
            [
                'key' => 'expiry-check',
                'cron' => '0 8 * * *',
                'perTenant' => true,
                'job' => Jobs\ExpiryCheckJob::class,
            ],
        ];
    }
}
