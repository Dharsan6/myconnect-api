<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Disposition;
use App\Http\Controllers\Controller;
use App\Http\Requests\Calls\ListCallsRequest;
use App\Http\Requests\Calls\SaveDispositionRequest;
use App\Http\Requests\Calls\StartCallRequest;
use App\Http\Resources\CallResource;
use App\Models\Call;
use App\Queries\ListCallsQuery;
use App\Services\SaveCallDisposition;
use App\Services\StartOutboundCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class CallController extends Controller
{
    public function index(ListCallsRequest $request, ListCallsQuery $query): JsonResponse
    {
        Gate::authorize('viewAny', Call::class);

        $validated = $request->validated();
        $pendingOnly = ($validated['disposition'] ?? null) === 'pending';
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;

        $result = $query->execute(
            user: $request->user(),
            pendingOnly: $pendingOnly,
            limit: $limit,
            cursor: $validated['cursor'] ?? null,
        );

        return response()->json([
            'data' => CallResource::collection($result['items'])->resolve($request),
            'next_cursor' => $result['next_cursor'],
        ]);
    }

    public function store(StartCallRequest $request, StartOutboundCall $service): JsonResponse
    {
        $validated = $request->validated();

        $result = $service->execute(
            employee: $request->user(),
            clientRequestId: $validated['client_request_id'],
            leadId: isset($validated['lead_id']) ? (int) $validated['lead_id'] : null,
            followUpId: isset($validated['follow_up_id']) ? (int) $validated['follow_up_id'] : null,
            phone: $validated['phone'] ?? null,
        );

        return CallResource::make($result['call'])
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }

    public function show(Call $call): CallResource
    {
        Gate::authorize('view', $call);

        $call->loadMissing('customer:id,branch_id,name,phone');

        return CallResource::make($call);
    }

    public function saveDisposition(
        SaveDispositionRequest $request,
        Call $call,
        SaveCallDisposition $service,
    ): CallResource {
        $validated = $request->validated();

        $updated = $service->execute(
            call: $call,
            actor: $request->user(),
            disposition: Disposition::from($validated['disposition']),
            notes: $validated['notes'] ?? null,
            callbackAt: $validated['callback_at'] ?? null,
        );

        return CallResource::make($updated);
    }
}
