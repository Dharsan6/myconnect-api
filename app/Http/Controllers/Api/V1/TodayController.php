<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CallResource;
use App\Http\Resources\FollowUpResource;
use App\Http\Resources\LeadResource;
use App\Queries\TodayWorkspaceQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TodayController extends Controller
{
    public function show(Request $request, TodayWorkspaceQuery $query): JsonResponse
    {
        $today = $query->execute($request->user());

        return response()->json([
            'pending_outcome' => $today['pending_outcome'] !== null
                ? CallResource::make($today['pending_outcome'])->resolve($request)
                : null,
            'assigned_leads' => LeadResource::collection($today['assigned_leads'])->resolve($request),
            'callbacks_due_today' => FollowUpResource::collection($today['callbacks_due_today'])->resolve($request),
            'overdue_follow_ups' => FollowUpResource::collection($today['overdue_follow_ups'])->resolve($request),
        ]);
    }
}
