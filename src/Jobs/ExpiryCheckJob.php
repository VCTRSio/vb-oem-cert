<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Jobs;

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\TenantContext;
use Vctrs\Plugins\VbOemCert\Models\AlertLog;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

/**
 * Daily per-tenant expiry sweep — the PHP port of core's expiryCheckFn.
 *
 * Scans up to 500 active, expiry-dated, non-expired certifications for the
 * bound tenant. Past-expiry certs are marked 'expired' and emit an
 * oem_cert.expired feed event (the PHP analog of core's
 * oem-cert/certification.expired domain event). Certs within 30 days flip to
 * 'expiring_soon'. The 90/60/30-day alert handlers are dispatched from the
 * persisted alert_<N>_sent_at stamp columns, gated by the alert<N>Enabled
 * settings (see QOL DIVERGENCE below), so a near cert can fire all three in one
 * run.
 *
 * QOL DIVERGENCE (see docs/superpowers/qol-divergences.md): core DECLARES the
 * alert90Enabled/alert60Enabled/alert30Enabled flags (manifest; schema.ts:110-112;
 * types.ts:51-53; README documents the 90/60/30 alerts) but its scheduledScanFn
 * fires every threshold UNCONDITIONALLY and never loads settings at all — the
 * flags are only touched by the settings CRUD router, so toggling them off does
 * nothing in core. We wire them: a threshold whose flag is false (default true)
 * is skipped, and its alert_<N>_sent_at stamp stays null. When every flag is
 * true (the default), behavior is identical to before.
 *
 * QOL DIVERGENCE (manager escalation — the LARGEST of the batch: an entire
 * outlined-but-unwired feature): core outlines the whole escalation feature in
 * its schema/types/README — escalationEnabled (schema.ts:113, default true),
 * hr_manager_json (schema.ts:114), the escalated_at cert column (schema.ts:59) and
 * AlertType 'escalation' (types.ts:2) — and README:41 literally says hr_manager_json
 * "is not yet wired". Core has ZERO escalation runtime: nothing ever sets
 * escalated_at, no 'escalation' alert is ever fired, and escalationEnabled /
 * hrManagerJson are read nowhere. We wire it in escalateIfExpired() below; the
 * trigger/targeting/idempotency design is documented there (no core code to port).
 */
class ExpiryCheckJob extends PluginScheduledJob
{
    protected function run(): void
    {
        $settings = app(PluginSettings::class)->resolve('vb-oem-cert');
        $alert30Enabled = ($settings['alert30Enabled'] ?? true) !== false;
        $alert60Enabled = ($settings['alert60Enabled'] ?? true) !== false;
        $alert90Enabled = ($settings['alert90Enabled'] ?? true) !== false;
        // Manager-escalation settings (QOL DIVERGENCE, see class doc + escalateIfExpired()).
        $escalationEnabled = ($settings['escalationEnabled'] ?? true) !== false;
        $hrManagers = is_array($settings['hrManagerJson'] ?? null) ? $settings['hrManagerJson'] : [];

        $certs = StaffCertification::query()
            ->active()
            ->whereNotNull('expiry_date')
            ->where('status', '!=', 'expired')
            ->limit(500)
            ->get();

        foreach ($certs as $cert) {
            $days = $cert->daysRemaining();

            if ($days === null) {
                continue;
            }

            // ── Mark expired ──────────────────────────────────────────────
            if ($days < 0) {
                StaffCertification::query()
                    ->whereKey($cert->id)
                    ->update(['status' => 'expired', 'updated_at' => now()]);

                try {
                    event(new FeedEventRequested(
                        tenantType: $cert->tenant_type,
                        tenantId: $cert->tenant_id,
                        actorType: 'system',
                        actorId: TenantContext::SYSTEM_ACTOR,
                        sourceType: 'vb-oem-cert',
                        sourceId: (string) $cert->id,
                        pluginNamespace: 'vb-oem-cert',
                        eventType: 'oem_cert.expired',
                        summary: "Certification expired: {$cert->certification_name} — {$cert->staff_name}",
                    ));
                } catch (\Throwable $e) {
                    report($e);
                }

                if ($escalationEnabled) {
                    $this->escalateIfExpired($cert, $hrManagers);
                }

                continue;
            }

            // ── Flip to expiring_soon within 30 days ──────────────────────
            if ($days <= 30 && $cert->status !== 'expiring_soon') {
                StaffCertification::query()
                    ->whereKey($cert->id)
                    ->update(['status' => 'expiring_soon', 'updated_at' => now()]);
            }

            // Dispatch each threshold from the in-memory (pre-run) stamp
            // columns; the CertExpiryAlertJob stamps them so a later run is a
            // no-op. A near cert can fire all three thresholds at once. Each
            // threshold is additionally gated by its alert<N>Enabled setting
            // (QOL DIVERGENCE, see class doc): when a flag is false the alert is
            // never dispatched and its alert_<N>_sent_at stamp stays null.
            if ($alert30Enabled && $days <= 30 && $cert->alert_30_sent_at === null) {
                dispatch(new CertExpiryAlertJob($cert->tenant_type, $cert->tenant_id, $cert->id, '30_day', $days));
            }

            if ($alert60Enabled && $days <= 60 && $cert->alert_60_sent_at === null) {
                dispatch(new CertExpiryAlertJob($cert->tenant_type, $cert->tenant_id, $cert->id, '60_day', $days));
            }

            if ($alert90Enabled && $days <= 90 && $cert->alert_90_sent_at === null) {
                dispatch(new CertExpiryAlertJob($cert->tenant_type, $cert->tenant_id, $cert->id, '90_day', $days));
            }
        }
    }

    /**
     * QOL DIVERGENCE (see docs/superpowers/qol-divergences.md): manager escalation.
     * Core outlined this feature (escalationEnabled schema.ts:113 default true,
     * hr_manager_json schema.ts:114, escalated_at schema.ts:59, AlertType
     * 'escalation' types.ts:2; README:41 says hr_manager_json is "not yet wired")
     * but shipped ZERO runtime for it. There is no core code to port, so the
     * design is ours and documented here:
     *
     *  - TRIGGER: a certification that is EXPIRED (reached this branch via
     *    days < 0) AND has escalated_at still NULL, when escalationEnabled is true
     *    (default). Expiry is the escalation trigger — an expired cert is the
     *    unambiguous "past due" state core's own status machine already reaches,
     *    and it's a strictly stronger condition than the 30-day alert (which core
     *    also outlines as the escalation precursor), so escalation always follows
     *    a cert that has moved fully past its deadline.
     *  - IDEMPOTENCY GUARD: escalated_at. We stamp it here (same run that marks the
     *    cert expired), and an already-stamped cert is skipped — so a daily re-run
     *    never re-escalates. This mirrors how alert_<N>_sent_at guards the alert
     *    thresholds.
     *  - ALERT LOG: one AlertLog row with alert_type='escalation', matching the
     *    exact shape CertExpiryAlertJob uses (certification_id + staff_id + sent_at).
     *  - TARGETING: one high-priority TaskRequested per HR manager id in the
     *    hrManagerJson setting (assignedTo each). We chose one-task-per-manager
     *    over a single shared task so each HR manager gets an individually
     *    assigned, actionable task in the tasks plugin. hrManagerJson is stored as
     *    an 'object'-typed admin setting defaulting to [] (PluginSettings
     *    validateField accepts any array for 'object'); it is tenant-scoped through
     *    the same cascade the alert flags use.
     *  - EMPTY TARGET: when hrManagerJson is empty the escalation still OCCURRED —
     *    escalated_at is stamped and the 'escalation' AlertLog is written — but no
     *    TaskRequested is fired (there is no one to assign it to).
     *
     * @param  list<mixed>  $hrManagers
     */
    private function escalateIfExpired(StaffCertification $cert, array $hrManagers): void
    {
        if ($cert->escalated_at !== null) {
            return; // already escalated — idempotency guard
        }

        StaffCertification::query()
            ->whereKey($cert->id)
            ->update(['escalated_at' => now(), 'updated_at' => now()]);

        AlertLog::create([
            'certification_id' => $cert->id,
            'staff_id' => $cert->staff_id,
            'alert_type' => 'escalation',
            'sent_at' => now(),
        ]);

        $title = "[{$cert->brand}] ESCALATION: {$cert->certification_name} has EXPIRED — {$cert->staff_name}";
        $description = implode("\n", [
            "Staff Member: {$cert->staff_name}",
            "Certification: {$cert->certification_name}",
            "Brand: {$cert->brand}",
            'Status: EXPIRED',
            'ACTION REQUIRED: This certification has lapsed. Please intervene to bring the staff member back into compliance.',
        ]);

        foreach ($hrManagers as $managerId) {
            if (! is_string($managerId) || $managerId === '') {
                continue;
            }

            event(new TaskRequested(
                pluginNamespace: 'vb-oem-cert',
                tenantType: (string) $cert->tenant_type,
                tenantId: (string) $cert->tenant_id,
                requestedBy: TenantContext::SYSTEM_ACTOR,
                title: $title,
                description: $description,
                priority: 'high',
                assignedTo: $managerId,
            ));
        }
    }
}
