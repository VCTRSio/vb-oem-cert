<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Jobs;

use App\Events\TaskRequested;
use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\TenantContext;
use Vctrs\Plugins\VbOemCert\Models\AlertLog;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

/**
 * Per-cert alert handler — the PHP port of core's certExpiryAlertFn.
 *
 * Stamps the matching alert_<N>_sent_at column, writes an oem_cert_alert_log
 * row, and fires a TaskRequested with a graded priority (30_day -> urgent,
 * 60_day -> high, 90_day -> normal). Title/description are ported verbatim
 * from core. The tenant is bound by the base job before run().
 */
class CertExpiryAlertJob extends PluginScheduledJob
{
    public function __construct(
        ?string $tenantType,
        ?string $tenantId,
        private readonly string $certId,
        private readonly string $alertType,
        private readonly int $daysRemaining,
    ) {
        parent::__construct($tenantType, $tenantId);
    }

    protected function run(): void
    {
        $column = match ($this->alertType) {
            '90_day' => 'alert_90_sent_at',
            '60_day' => 'alert_60_sent_at',
            default => 'alert_30_sent_at',
        };

        StaffCertification::query()
            ->whereKey($this->certId)
            ->update([$column => now(), 'updated_at' => now()]);

        $cert = StaffCertification::query()->find($this->certId);

        if ($cert === null) {
            return;
        }

        AlertLog::create([
            'certification_id' => $this->certId,
            'staff_id' => $cert->staff_id,
            'alert_type' => $this->alertType,
            'sent_at' => now(),
        ]);

        $priority = match ($this->alertType) {
            '30_day' => 'urgent',
            '60_day' => 'high',
            default => 'normal',
        };

        $plural = $this->daysRemaining === 1 ? '' : 's';
        $title = "[{$cert->brand}] {$cert->certification_name} expires in {$this->daysRemaining} day{$plural} — {$cert->staff_name}";

        $description = implode("\n", [
            "Staff Member: {$cert->staff_name}",
            "Certification: {$cert->certification_name}",
            "Brand: {$cert->brand}",
            "Days Remaining: {$this->daysRemaining}",
            'Alert Level: '.str_replace('_', '-', $this->alertType),
            $this->alertType === '30_day'
                ? 'ACTION REQUIRED: This certification expires within 30 days. Please schedule renewal immediately.'
                : 'Please arrange renewal before the certification expires.',
        ]);

        event(new TaskRequested(
            pluginNamespace: 'vb-oem-cert',
            tenantType: (string) $this->tenantType,
            tenantId: (string) $this->tenantId,
            requestedBy: TenantContext::SYSTEM_ACTOR,
            title: $title,
            description: $description,
            priority: $priority,
        ));
    }
}
