<?php

namespace Vctrs\Plugins\VbOemCert\Models;

use App\Plugins\PluginModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $certification_id
 * @property string|null $staff_id
 * @property string $alert_type
 * @property string|null $task_id
 * @property Carbon $sent_at
 * @property Carbon $created_at
 */
class AlertLog extends PluginModel
{
    public $timestamps = false;

    protected $table = 'oem_cert_alert_log';

    protected $casts = [
        'sent_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<StaffCertification, $this> */
    public function certification(): BelongsTo
    {
        return $this->belongsTo(StaffCertification::class, 'certification_id');
    }
}
