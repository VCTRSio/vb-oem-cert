<?php

namespace Vctrs\Plugins\VbOemCert\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRequirementRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'brand' => 'sometimes|string|min:1|max:100',
            'certificationName' => 'sometimes|string|min:1|max:200',
            'description' => 'sometimes|nullable|string|max:1000',
            'renewalFrequencyMonths' => 'sometimes|integer|min:1|max:120',
            'minPassingScore' => 'sometimes|nullable|integer|min:0|max:100',
            'requiredTrainingHours' => 'sometimes|nullable|integer|min:0|max:1000',
            'trainingModuleKey' => 'sometimes|nullable|string|max:200',
            'isActive' => 'sometimes|boolean',
        ];
    }
}
