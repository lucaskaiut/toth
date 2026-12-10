<?php

namespace App\Modules\FollowUp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\FollowUp\Domain\Models\FollowUpRule;
use App\Modules\FollowUp\Domain\Services\FollowUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FollowUpRuleController extends Controller
{
    public function __construct(
        private readonly FollowUpService $followUpService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $request->user()->company_id;
        $rules = $this->followUpService->seedDefaultRulesForCompany($companyId);

        return response()->json(['data' => $rules->values()]);
    }

    public function update(Request $request, FollowUpRule $rule): JsonResponse
    {
        $companyId = (int) $request->user()->company_id;
        abort_if($rule->company_id !== $companyId, 404);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'delay_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'template_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'template_language' => ['sometimes', 'string', 'max:16'],
            'message_content' => ['sometimes', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $rule->update($validated);

        return response()->json(['data' => $rule->fresh()]);
    }
}
