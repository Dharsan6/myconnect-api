<?php

namespace App\Jobs;

use App\Enums\RecordingStatus;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use App\Services\Recordings\IngestCallRecording;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Downloads an authenticated Plivo recording to private S3 storage asynchronously.
 * Never holds database locks during network I/O and cleans up temporary files cleanly.
 */
class IngestCallRecordingJob implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [15, 60, 180];

    public function __construct(
        public readonly int $recordingId,
        public readonly string $sourceUrl,
    ) {}

    public function handle(IngestCallRecording $service): void
    {
        $service->ingest($this->recordingId, $this->sourceUrl);
    }

    public function failed(Throwable $exception): void
    {
        BranchScope::withoutBranchScope(function () use ($exception): void {
            Recording::query()
                ->whereKey($this->recordingId)
                ->where('status', '!=', RecordingStatus::Stored->value)
                ->update([
                    'status' => RecordingStatus::Failed->value,
                    'storage_key' => null,
                    'failure_reason' => substr($exception->getMessage(), 0, 250),
                ]);
        });

        Log::error('IngestCallRecordingJob failed permanently', [
            'job' => 'IngestCallRecordingJob',
            'recording_id' => $this->recordingId,
            'error_class' => $exception::class,
        ]);
    }
}
