<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\FollowUp\UpdateFollowUpAction;
use App\Enums\FollowUpStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tasks\ListFollowUpsRequest;
use App\Http\Requests\Tasks\UpdateFollowUpRequest;
use App\Http\Resources\FollowUpResource;
use App\Models\FollowUp;
use App\Queries\ListFollowUpsQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class FollowUpController extends Controller
{
    public function index(ListFollowUpsRequest $request, ListFollowUpsQuery $query): JsonResponse
    {
        Gate::authorize('viewAny', FollowUp::class);

        $validated = $request->validated();
        $status = isset($validated['status']) ? FollowUpStatus::from($validated['status']) : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;

        $result = $query->execute(
            user: $request->user(),
            status: $status,
            limit: $limit,
            cursor: $validated['cursor'] ?? null,
        );

        return response()->json([
            'data' => FollowUpResource::collection($result['items'])->resolve($request),
            'next_cursor' => $result['next_cursor'],
        ]);
    }

    public function update(
        UpdateFollowUpRequest $request,
        FollowUp $followUp,
        UpdateFollowUpAction $action,
    ): FollowUpResource {
        Gate::authorize('update', $followUp);

        $validated = $request->validated();

        $updated = $action->execute(
            followUp: $followUp,
            actor: $request->user(),
            action: $validated['action'],
            dueAt: $validated['due_at'] ?? null,
            notes: $validated['notes'] ?? null,
        );

        return FollowUpResource::make($updated);
    }
}
