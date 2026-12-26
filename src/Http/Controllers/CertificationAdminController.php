<?php

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbOemCert\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbOemCert\Models\StaffCertification;
use Vctrs\Plugins\VbOemCert\Support\UniqueCertification;

class CertificationAdminController extends AdminController
{
    public function update(Request $request, string $id): JsonResponse
    {
        return UniqueCertification::write(fn () => parent::update($request, $id));
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return UniqueCertification::write(fn () => parent::restore($request, $id));
    }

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
