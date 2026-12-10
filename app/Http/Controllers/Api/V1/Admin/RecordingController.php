<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\RecordingStatus;
use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Recording;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Administrative-only recording playback endpoint.
 * Separate from employee-facing OpenAPI schemas and protected by explicit RecordingPolicy.
 */
class RecordingController extends Controller
{
    public function show(Request $request, Call $call): JsonResponse
    {
        Gate::authorize('viewAny', Recording::class);

        /** @var Recording|null $recording */
        $recording = Recording::query()
            ->where('call_id', $call->id)
            ->orderByDesc('id')
            ->first();

        if ($recording === null || $recording->status !== RecordingStatus::Stored || ! is_string($recording->storage_key) || $recording->storage_key === '') {
            abort(404, 'Recording not found.');
        }

        Gate::authorize('view', $recording);

        $ttlMinutes = max(1, min(15, (int) config('myconnect.recordings.url_ttl_minutes', 5)));
        $expiresAt = CarbonImmutable::now('UTC')->addMinutes($ttlMinutes);
        $diskName = (string) config('myconnect.recordings.disk', 's3');

        $playbackUrl = Storage::disk($diskName)->temporaryUrl($recording->storage_key, $expiresAt);

        $user = $request->user();
        Log::info('Authorized admin recording playback URL issued', [
            'user_id' => $user?->id,
            'role' => $user?->role?->value,
            'user_branch_id' => $user?->branch_id,
            'call_id' => $call->id,
            'recording_id' => $recording->id,
            'recording_branch_id' => $recording->branch_id,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);

        return response()->json([
            'recording' => [
                'id' => $recording->id,
                'call_id' => $recording->call_id,
                'branch_id' => $recording->branch_id,
                'file_format' => $recording->file_format,
                'mime_type' => $recording->mime_type,
                'size_bytes' => $recording->size_bytes,
                'duration_seconds' => $recording->duration,
                'playback_url' => $playbackUrl,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
        ]);
    }
}
