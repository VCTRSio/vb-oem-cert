<?php

namespace Vctrs\Plugins\VbOemCert\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCertificationRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'issuedDate' => 'sometimes|nullable|string',
            'expiryDate' => 'sometimes|nullable|string',
            'score' => 'sometimes|nullable|integer|min:0|max:100',
            'status' => 'sometimes|in:current,expiring_soon,expired,pending',
            'vaultDocumentId' => 'sometimes|nullable|uuid',
            'notes' => 'sometimes|nullable|string',
        ];
    }
}
