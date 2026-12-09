<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tasks\ActivityRequest;
use App\Http\Resources\CallResource;
use App\Services\ActivityMetrics;
use Illuminate\Http\JsonResponse;

class ActivityController extends Controller
{
    public function show(ActivityRequest $request, ActivityMetrics $metrics): JsonResponse
    {
        $range = $request->validated('range') ?? ActivityMetrics::RANGE_WEEK;

        $activity = $metrics->forEmployee($request->user(), $range);

        return response()->json([
            'range' => $activity['range'],
            'counts' => $activity['counts'],
            'recent_calls' => CallResource::collection($activity['recent_calls'])->resolve($request),
        ]);
    }
}
