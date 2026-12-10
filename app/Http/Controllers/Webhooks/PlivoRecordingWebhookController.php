<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\RecordingStatus;
use App\Http\Controllers\Controller;
use App\Jobs\IngestCallRecordingJob;
use App\Models\Call;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use App\Models\WebhookEvent;
use App\Services\Recordings\RecordingUrlValidator;
use App\Services\Telephony\PlivoWebhookPayloadSanitizer;
use App\Services\Telephony\ProcessPlivoCallWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Handles V3-signed Plivo recording completion webhooks idempotently and enqueues
 * asynchronous recording download into private S3 storage after transaction commit.
 */
class PlivoRecordingWebhookController extends Controller
{
    public function __construct(
        private readonly PlivoWebhookPayloadSanitizer $sanitizer,
        private readonly ProcessPlivoCallWebhook $processor,
        private readonly RecordingUrlValidator $urlValidator,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $sanitized = $this->sanitizer->sanitize($request, 'recording');

        $recordingId = $this->firstNonEmpty([
            $sanitized['RecordingID'] ?? null,
            $sanitized['recording_id'] ?? null,
        ]);

        $rawUrl = $this->firstNonEmpty([
            $request->input('RecordUrl'),
            $request->input('recording_url'),
        ]);

        if ($recordingId === null || $rawUrl === null) {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => 'Missing required recording metadata.',
                ],
            ], 422);
        }

        try {
            $validatedUrl = $this->urlValidator->validate($rawUrl);
        } catch (InvalidArgumentException) {
            return response()->json([
                'error' => [
                    'code' => 'VALIDATION_FAILED',
                    'message' => 'Recording URL failed security policy validation.',
                ],
            ], 422);
        }

        $format = $this->resolveFormat($sanitized, $validatedUrl);
        $duration = $this->resolveDurationSeconds($sanitized);
        $uniqueKey = $this->sanitizer->uniqueKey('recording', $sanitized);
        $nowUtc = CarbonImmutable::now('UTC');

        $outcome = BranchScope::withoutBranchScope(function () use (
            $sanitized,
            $recordingId,
            $format,
            $duration,
            $uniqueKey,
            $nowUtc,
        ): array {
            return DB::transaction(function () use (
                $sanitized,
                $recordingId,
                $format,
                $duration,
                $uniqueKey,
                $nowUtc,
            ): array {
                $locatedCall = $this->processor->locateCall($sanitized);
                if ($locatedCall === null) {
                    return ['http' => 404, 'code' => 'NOT_FOUND', 'message' => 'Referenced call not found.'];
                }

                /** @var Call $call */
                $call = Call::query()->whereKey($locatedCall->id)->lockForUpdate()->firstOrFail();

                if ($this->processor->hasConflictingIdentifiers($call, $sanitized)) {
                    return ['http' => 403, 'code' => 'FORBIDDEN', 'message' => 'Recording call identifiers do not match.'];
                }

                // Read before FOR UPDATE on provider_recording_id to avoid gap locks on fresh keys.
                $existing = Recording::query()
                    ->where('provider_recording_id', $recordingId)
                    ->first();

                if ($existing === null) {
                    try {
                        $existing = Recording::query()->create([
                            'branch_id' => $call->branch_id,
                            'call_id' => $call->id,
                            'provider_recording_id' => $recordingId,
                            'storage_key' => null,
                            'status' => RecordingStatus::Pending,
                            'file_format' => $format,
                            'duration' => $duration,
                            'created_at' => $nowUtc,
                        ]);

                        $this->recordWebhookEvent($uniqueKey, $sanitized, $nowUtc);

                        return [
                            'http' => 202,
                            'dispatch_id' => $existing->id,
                            'recording_status' => RecordingStatus::Pending->value,
                        ];
                    } catch (UniqueConstraintViolationException) {
                        // Fall through to locked read
                    } catch (QueryException $e) {
                        if (! $this->isDuplicateKey($e)) {
                            throw $e;
                        }
                    }
                }

                /** @var Recording $locked */
                $locked = Recording::query()
                    ->where('provider_recording_id', $recordingId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->call_id !== $call->id) {
                    return [
                        'http' => 422,
                        'code' => 'VALIDATION_FAILED',
                        'message' => 'Recording identifier belongs to a different call.',
                    ];
                }

                $this->recordWebhookEvent($uniqueKey, $sanitized, $nowUtc);

                if ($locked->status === RecordingStatus::Stored && is_string($locked->storage_key) && $locked->storage_key !== '') {
                    return [
                        'http' => 200,
                        'dispatch_id' => null,
                        'recording_status' => RecordingStatus::Stored->value,
                    ];
                }

                // Only dispatch if failed previously or no pending ingestion ran yet; retry safely on Failed/Pending.
                $shouldDispatch = $locked->status === RecordingStatus::Failed
                    || ($locked->status === RecordingStatus::Pending && $locked->updated_at === null)
                    || ($locked->status === RecordingStatus::Pending && $locked->updated_at?->lte($nowUtc->subSeconds(10)));

                if ($locked->status === RecordingStatus::Failed) {
                    $locked->forceFill([
                        'status' => RecordingStatus::Pending,
                        'file_format' => $format,
                        'duration' => $duration ?? $locked->duration,
                        'failure_reason' => null,
                    ])->save();
                    $shouldDispatch = true;
                } elseif ($duration !== null && $locked->duration === null) {
                    $locked->forceFill(['duration' => $duration])->save();
                }

                return [
                    'http' => 202,
                    'dispatch_id' => $shouldDispatch ? $locked->id : null,
                    'recording_status' => $locked->status->value,
                ];
            }, attempts: 3);
        });

        if (isset($outcome['code'])) {
            return response()->json([
                'error' => [
                    'code' => $outcome['code'],
                    'message' => $outcome['message'],
                ],
            ], $outcome['http']);
        }

        if (($outcome['dispatch_id'] ?? null) !== null) {
            IngestCallRecordingJob::dispatch((int) $outcome['dispatch_id'], $validatedUrl);
        }

        return response()->json([
            'status' => 'ok',
            'recording_status' => $outcome['recording_status'],
        ], $outcome['http']);
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function recordWebhookEvent(string $uniqueKey, array $sanitized, CarbonImmutable $nowUtc): void
    {
        try {
            WebhookEvent::query()->create([
                'provider' => 'plivo',
                'unique_key' => $uniqueKey,
                'payload' => $sanitized,
                'processed_at' => $nowUtc,
                'last_dispatched_at' => $nowUtc,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Safe idempotent duplicate
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }
        }
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmpty(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function resolveFormat(array $sanitized, string $url): string
    {
        $raw = strtolower(trim((string) ($sanitized['RecordingFormat'] ?? $sanitized['file_format'] ?? '')));
        if ($raw === 'wav') {
            return 'wav';
        }
        if ($raw === 'mp3') {
            return 'mp3';
        }

        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (str_ends_with($path, '.wav')) {
            return 'wav';
        }

        return 'mp3';
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function resolveDurationSeconds(array $sanitized): ?int
    {
        $seconds = $sanitized['RecordingDuration'] ?? $sanitized['recording_duration'] ?? null;
        if (is_numeric($seconds) && (int) $seconds >= 0) {
            return (int) $seconds;
        }

        $ms = $sanitized['RecordingDurationMs'] ?? null;
        if (is_numeric($ms) && (int) $ms >= 0) {
            return (int) round(((int) $ms) / 1000);
        }

        return null;
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;

        return in_array((string) $sqlState, ['23000', '23505'], true);
    }
}
