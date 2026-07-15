<?php

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use Vctrs\Plugins\VbOemCert\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbOemCert\Models\Requirement;

/**
 * Per-table admin mutations for oem_cert_requirements — audited edit,
 * soft-delete (deleted_at) and restore. Mirrors the Next.js oem-cert
 * admin-router (updateRequirement / softDeleteRequirement / restoreRequirement
 * + the oem_cert_requirements audit-restore registrar).
 */
class RequirementAdminController extends AdminController
{
    protected function model(): string
    {
        return Requirement::class;
    }

    protected function rules(): array
    {
        return [
            'brand' => ['sometimes', 'string', 'max:100'],
            'certification_name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'renewal_frequency_months' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'min_passing_score' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'required_training_hours' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    protected function permission(): string
    {
        return 'oem_cert.admin.manage.rooftop';
    }

    protected function procedurePrefix(): string
    {
        return 'vb-oem-cert';
    }
}
