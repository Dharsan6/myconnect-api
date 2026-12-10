<?php

namespace App\Console\Commands;

use App\Enums\RecordingStatus;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes call recordings older than the configured retention period.
 * Does nothing unless RECORDINGS_RETENTION_DAYS (or --days) is explicitly configured.
 */
class PurgeExpiredRecordings extends Command
{
    protected $signature = 'recordings:purge-expired
        {--days= : Explicit positive retention period in days (overrides RECORDINGS_RETENTION_DAYS)}
        {--dry-run : Show matching recordings without deleting storage objects or rows}';

    protected $description = 'Securely purge expired call recordings from private storage and database';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $retentionDays = $daysOption !== null && is_numeric($daysOption)
            ? (int) $daysOption
            : config('myconnect.recordings.retention_days');

        if (! is_int($retentionDays) || $retentionDays <= 0) {
            $this->warn('No positive retention period configured (RECORDINGS_RETENTION_DAYS / --days). Skipping purge.');

            return self::SUCCESS;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($retentionDays);
        $diskName = (string) config('myconnect.recordings.disk', 's3');
        $dryRun = (bool) $this->option('dry-run');

        $deleted = 0;

        BranchScope::withoutBranchScope(function () use ($cutoff, $diskName, $dryRun, &$deleted): void {
            Recording::query()
                ->where(function ($q) use ($cutoff): void {
                    $q->where('stored_at', '<=', $cutoff)
                        ->orWhere(function ($q2) use ($cutoff): void {
                            $q2->whereNull('stored_at')->where('created_at', '<=', $cutoff);
                        });
                })
                ->orderBy('id')
                ->chunkById(100, function ($recordings) use ($diskName, $dryRun, &$deleted): void {
                    foreach ($recordings as $recording) {
                        if ($dryRun) {
                            $this->line(sprintf('DRY-RUN expired recording #%d (call #%d)', $recording->id, $recording->call_id));
                            $deleted++;

                            continue;
                        }

                        if ($recording->status === RecordingStatus::Stored && is_string($recording->storage_key) && $recording->storage_key !== '') {
                            if (Storage::disk($diskName)->exists($recording->storage_key)) {
                                Storage::disk($diskName)->delete($recording->storage_key);
                            }
                        }

                        Log::info('Purged expired recording', [
                            'recording_id' => $recording->id,
                            'call_id' => $recording->call_id,
                            'branch_id' => $recording->branch_id,
                        ]);

                        $recording->delete();
                        $deleted++;
                    }
                });
        });

        $this->info(sprintf(
            '%s %d expired recording(s) older than %d day(s).',
            $dryRun ? 'Matched (dry-run)' : 'Purged',
            $deleted,
            $retentionDays,
        ));

        return self::SUCCESS;
    }
}
