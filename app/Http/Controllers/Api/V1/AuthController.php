<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Auth\ActivateEmployeeAction;
use App\Actions\Auth\LoginEmployeeAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ActivateRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\LogoutRequest;
use App\Http\Resources\ProfileResource;
use App\Services\Realtime\TerminateReverbConnections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    public function activate(ActivateRequest $request, ActivateEmployeeAction $action): JsonResponse
    {
        $validated = $request->validated();

        $result = $action->execute(
            employeeIdentifier: $validated['employee_identifier'],
            plainActivationCode: $validated['activation_code'],
            password: $validated['password'],
            deviceName: $validated['device_name'] ?? null,
        );

        return response()->json([
            'token' => $result['token'],
            'profile' => ProfileResource::make($result['user']),
        ]);
    }

    public function login(LoginRequest $request, LoginEmployeeAction $action): JsonResponse
    {
        $validated = $request->validated();

        $result = $action->execute(
            employeeIdentifier: $validated['employee_identifier'],
            password: $validated['password'],
            deviceName: $validated['device_name'] ?? null,
        );

        return response()->json([
            'token' => $result['token'],
            'profile' => ProfileResource::make($result['user']),
        ]);
    }

    public function logout(LogoutRequest $request, TerminateReverbConnections $reverbTerminator): Response
    {
        $user = $request->user();
        $validated = $request->validated();

        $user->currentAccessToken()?->delete();

        $fcmToken = $validated['fcm_token'] ?? null;
        if (is_string($fcmToken) && $fcmToken !== '') {
            $user->deviceTokens()
                ->where('fcm_token', $fcmToken)
                ->delete();
        }

        if ($user->tokens()->doesntExist()) {
            $reverbTerminator->forUser($user->id);
        }

        return response()->noContent();
    }
}
