<?php

namespace Vctrs\Plugins\VbOemCert\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbOemCert\Http\Requests\StoreRequirementRequest;
use Vctrs\Plugins\VbOemCert\Http\Requests\UpdateRequirementRequest;
use Vctrs\Plugins\VbOemCert\Models\Requirement;

class RequirementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $brand = $request->query('brand');

        return ApiResponse::success([
            'requirements' => Requirement::query()
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->when(is_string($brand) && $brand !== '', fn ($q) => $q->where('brand', $brand))
                ->orderBy('brand')
                ->orderBy('certification_name')
                ->get(),
        ]);
    }

    public function store(StoreRequirementRequest $request): JsonResponse
    {
        $requirement = Requirement::create([
            'brand' => $request->input('brand'),
            'certification_name' => $request->input('certificationName'),
            'description' => $request->input('description'),
            'renewal_frequency_months' => (int) $request->input('renewalFrequencyMonths'),
            'min_passing_score' => $request->input('minPassingScore'),
            'required_training_hours' => $request->input('requiredTrainingHours'),
            'training_module_key' => $request->input('trainingModuleKey'),
            'is_active' => true,
            'created_by' => app(TenantContext::class)->userId(),
        ]);

        return ApiResponse::success(['id' => $requirement->id]);
    }

    public function update(UpdateRequirementRequest $request, string $id): JsonResponse
    {
        $requirement = Requirement::query()->findOrFail($id);

        $map = [
            'brand' => 'brand',
            'certificationName' => 'certification_name',
            'description' => 'description',
            'renewalFrequencyMonths' => 'renewal_frequency_months',
            'minPassingScore' => 'min_passing_score',
            'requiredTrainingHours' => 'required_training_hours',
            'trainingModuleKey' => 'training_module_key',
            'isActive' => 'is_active',
        ];

        foreach ($map as $input => $column) {
            if ($request->has($input)) {
                $requirement->{$column} = $request->input($input);
            }
        }

        $requirement->save();

        return ApiResponse::success(['id' => $requirement->id]);
    }

    public function destroy(string $id): JsonResponse
    {
        $requirement = Requirement::query()->findOrFail($id);

        $requirement->is_active = false;
        $requirement->save();

        return ApiResponse::success(['id' => $requirement->id]);
    }
}
