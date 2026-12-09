<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\ListInteractionsRequest;
use App\Http\Resources\InteractionResource;
use App\Models\Customer;
use App\Queries\ListCustomerInteractionsQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class CustomerInteractionController extends Controller
{
    public function index(
        ListInteractionsRequest $request,
        Customer $customer,
        ListCustomerInteractionsQuery $query,
    ): JsonResponse {
        Gate::authorize('view', $customer);

        $validated = $request->validated();
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;

        $result = $query->execute(
            user: $request->user(),
            customer: $customer,
            limit: $limit,
            cursor: $validated['cursor'] ?? null,
        );

        return response()->json([
            'data' => InteractionResource::collection($result['items'])->resolve($request),
            'next_cursor' => $result['next_cursor'],
        ]);
    }
}
