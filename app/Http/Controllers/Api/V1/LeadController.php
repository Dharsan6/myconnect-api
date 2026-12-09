<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\ListLeadsRequest;
use App\Http\Resources\LeadDetailResource;
use App\Http\Resources\LeadResource;
use App\Models\Lead;
use App\Queries\ListLeadsQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class LeadController extends Controller
{
    public function index(ListLeadsRequest $request, ListLeadsQuery $query): JsonResponse
    {
        Gate::authorize('viewAny', Lead::class);

        $validated = $request->validated();
        $status = isset($validated['status']) ? LeadStatus::from($validated['status']) : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;

        $result = $query->execute(
            user: $request->user(),
            search: $validated['q'] ?? null,
            status: $status,
            limit: $limit,
            cursor: $validated['cursor'] ?? null,
        );

        return response()->json([
            'data' => LeadResource::collection($result['items'])->resolve($request),
            'next_cursor' => $result['next_cursor'],
        ]);
    }

    public function show(Lead $lead): LeadDetailResource
    {
        Gate::authorize('view', $lead);

        $lead->loadMissing('customer:id,branch_id,name,phone,email,city,tags');

        return LeadDetailResource::make($lead);
    }
}
