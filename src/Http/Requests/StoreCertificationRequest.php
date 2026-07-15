<?php

namespace Vctrs\Plugins\VbOemCert\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCertificationRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'staffName' => 'required|string|max:200',
            'staffEmail' => 'nullable|email|max:200',
            'staffId' => 'nullable|uuid',
            'department' => 'nullable|string|max:200',
            'brand' => 'required|string|max:100',
            'certificationName' => 'required|string|max:200',
            'requirementId' => 'nullable|uuid',
            'issuedDate' => 'nullable|date_format:Y-m-d',
            'expiryDate' => 'nullable|date_format:Y-m-d',
            'score' => 'nullable|integer|min:0|max:100',
            'notes' => 'nullable|string',
        ];
    }
}
