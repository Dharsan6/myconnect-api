<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Availability;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UpdateAvailabilityRequest;
use App\Http\Resources\ProfileResource;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function show(Request $request): ProfileResource
    {
        return ProfileResource::make($request->user());
    }

    public function updateAvailability(UpdateAvailabilityRequest $request): ProfileResource
    {
        $user = $request->user();

        $user->forceFill([
            'availability' => Availability::from($request->validated('availability')),
        ])->save();

        return ProfileResource::make($user->fresh(['branch', 'team']));
    }
}
