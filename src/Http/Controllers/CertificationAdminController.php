<?php

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use Vctrs\Plugins\VbOemCert\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;

class CertificationAdminController extends AdminController
{
    protected function model(): string
    {
        return StaffCertification::class;
    }

    protected function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'max:50'],
            'certification_name' => ['sometimes', 'string', 'max:255'],
            'brand' => ['sometimes', 'string', 'max:100'],
            'score' => ['sometimes', 'nullable', 'integer'],
            'notes' => ['sometimes', 'nullable', 'string'],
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
