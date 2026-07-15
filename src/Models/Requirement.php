<?php

namespace Vctrs\Plugins\VbOemCert\Models;

use App\Plugins\Concerns\AdminManageable;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $brand
 * @property string $certification_name
 * @property string|null $description
 * @property int $renewal_frequency_months
 * @property int|null $min_passing_score
 * @property int|null $required_training_hours
 * @property string|null $training_module_key
 * @property bool $is_active
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property string|null $deleted_by_id
 * @property string|null $delete_reason
 * @property Carbon|null $edited_at
 * @property string|null $edited_by_id
 * @property int $edit_count
 */
class Requirement extends PluginModel implements AdminManageableModel
{
    use AdminManageable;

    protected $table = 'oem_cert_requirements';

    protected $casts = [
        'renewal_frequency_months' => 'integer',
        'min_passing_score' => 'integer',
        'required_training_hours' => 'integer',
        'is_active' => 'boolean',
        'edit_count' => 'integer',
        'edited_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /** @return HasMany<StaffCertification, $this> */
    public function certifications(): HasMany
    {
        // Exclude soft-deleted certs — StaffCertification uses AdminManageable's manual
        // soft-delete (no Laravel SoftDeletes global scope to auto-hide them).
        return $this->hasMany(StaffCertification::class, 'requirement_id')
            ->whereNull('oem_cert_staff_certifications.deleted_at');
    }
}
