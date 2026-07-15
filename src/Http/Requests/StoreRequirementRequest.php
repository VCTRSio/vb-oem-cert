<?php

namespace Vctrs\Plugins\VbOemCert\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRequirementRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'brand' => 'required|string|max:100',
            'certificationName' => 'required|string|max:200',
            'description' => 'nullable|string|max:1000',
            'renewalFrequencyMonths' => 'required|integer|min:1|max:120',
            'minPassingScore' => 'nullable|integer|min:0|max:100',
            'requiredTrainingHours' => 'nullable|integer|min:0|max:1000',
            'trainingModuleKey' => 'nullable|string|max:200',
        ];
    }
}
