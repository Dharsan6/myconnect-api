<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DevicePlatform;
use App\Http\Controllers\Controller;
use App\Http\Requests\Device\DeleteDeviceRequest;
use App\Http\Requests\Device\RegisterDeviceRequest;
use App\Models\DeviceToken;
use Illuminate\Http\Response;

class DeviceTokenController extends Controller
{
    public function store(RegisterDeviceRequest $request): Response
    {
        $validated = $request->validated();

        DeviceToken::query()->updateOrCreate(
            ['fcm_token' => $validated['fcm_token']],
            [
                'user_id' => $request->user()->id,
                'platform' => DevicePlatform::from($validated['platform']),
            ],
        );

        return response()->noContent();
    }

    public function destroy(DeleteDeviceRequest $request): Response
    {
        $request->user()
            ->deviceTokens()
            ->where('fcm_token', $request->validated('fcm_token'))
            ->delete();

        return response()->noContent();
    }
}
