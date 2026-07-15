<?php

namespace Vctrs\Plugins\VbOemCert\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string|null $requirement_id
 * @property string|null $staff_id
 * @property string $staff_name
 * @property string|null $staff_email
 * @property string|null $department
 * @property string $certification_name
 * @property string $brand
 * @property string|null $issued_date
 * @property string|null $expiry_date
 * @property int|null $score
 * @property string $status
 * @property string|null $vault_document_id
 * @property string|null $notes
 * @property Carbon|null $alert_90_sent_at
 * @property Carbon|null $alert_60_sent_at
 * @property Carbon|null $alert_30_sent_at
 * @property Carbon|null $escalated_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by_id
 * @property string|null $delete_reason
 * @property Carbon|null $edited_at
 * @property string|null $edited_by_id
 * @property int $edit_count
 */
class StaffCertification extends PluginModel implements AdminManageableModel
{
    use AdminManageable;

    protected $table = 'oem_cert_staff_certifications';

    /** @var array<int, string> */
    public const SAFE_FIELDS = [
        'id', 'tenant_type', 'tenant_id',
        'requirement_id', 'staff_id',
        'staff_name', 'staff_email', 'department',
        'certification_name', 'brand',
        'issued_date', 'expiry_date',
        'score', 'status',
        'vault_document_id', 'notes',
        'alert_90_sent_at', 'alert_60_sent_at', 'alert_30_sent_at', 'escalated_at',
        'created_at', 'updated_at',
        'deleted_at', 'deleted_by_id', 'delete_reason',
        'edited_at', 'edited_by_id', 'edit_count',
    ];

    protected $casts = [
        'score' => 'integer',
        'alert_90_sent_at' => 'datetime',
        'alert_60_sent_at' => 'datetime',
        'alert_30_sent_at' => 'datetime',
        'escalated_at' => 'datetime',
    ];

    /** @return BelongsTo<Requirement, $this> */
    public function requirement(): BelongsTo
    {
        return $this->belongsTo(Requirement::class, 'requirement_id');
    }

    /**
     * Days until expiry (negative when already expired), null without an
     * expiry date. expiry_date is a text column (YYYY-MM-DD).
     */
    public function daysRemaining(): ?int
    {
        if (empty($this->expiry_date)) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays(
            Carbon::parse($this->expiry_date)->startOfDay(),
            false,
        );
    }

    /**
     * Effective status computed from the expiry date, mirroring the
     * Next.js oemCert overview semantics.
     */
    public function computedStatus(): string
    {
        $days = $this->daysRemaining();

        if ($days === null) {
            return $this->status ?: 'pending';
        }

        if ($days < 0) {
            return 'expired';
        }

        if ($days <= 90) {
            return 'expiring_soon';
        }

        return 'current';
    }
}
