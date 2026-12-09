<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Calls\StartCallRequest;
use App\Http\Resources\CallResource;
use App\Services\WebOutboundCallEntryPoint;
use Illuminate\Http\JsonResponse;

/**
 * Internal web demonstration controller sharing the exact validation, Sanctum auth,
 * CallResource envelope, and StartOutboundCall rules as mobile `/api/v1/calls`.
 */
class WebDemoCallController extends Controller
{
    public function store(StartCallRequest $request, WebOutboundCallEntryPoint $webEntryPoint): JsonResponse
    {
        $validated = $request->validated();

        $result = $webEntryPoint->startCall(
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
}
