<?php

namespace App\Services\Recordings;

use App\Enums\RecordingStatus;
use App\Models\Call;
use App\Models\Recording;
use App\Models\Scopes\BranchScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Downloads an authenticated provider recording outside any DB transaction/lock,
 * verifies audio format/size limits, streams into private S3 storage, and marks
 * the `Recording` row `stored` only after persistence succeeds.
 */
class IngestCallRecording
{
    public function __construct(
        private readonly RecordingUrlValidator $urlValidator,
    ) {}

    public function ingest(int $recordingId, string $sourceUrl): void
    {
        $claim = BranchScope::withoutBranchScope(function () use ($recordingId): ?array {
            return DB::transaction(function () use ($recordingId): ?array {
                /** @var Recording|null $recording */
                $recording = Recording::query()
                    ->whereKey($recordingId)
                    ->lockForUpdate()
                    ->first();

                if ($recording === null) {
                    return null;
                }

                if ($recording->status === RecordingStatus::Stored && is_string($recording->storage_key) && $recording->storage_key !== '') {
                    return ['already_stored' => true];
                }

                $call = Call::query()->whereKey($recording->call_id)->first();
                if ($call === null) {
                    $recording->forceFill([
                        'status' => RecordingStatus::Failed,
                        'storage_key' => null,
                        'failure_reason' => 'missing_call',
                    ])->save();

                    return ['already_stored' => true];
                }

                // Never fabricate a branch_id for unmatched inbound calls.
                $branchSegment = $recording->branch_id !== null
                    ? (string) $recording->branch_id
                    : 'unassigned';

                return [
                    'already_stored' => false,
                    'recording_id' => $recording->id,
                    'call_id' => $recording->call_id,
                    'branch_id' => $recording->branch_id,
                    'branch_segment' => $branchSegment,
                    'file_format' => $this->normalizeFormat((string) ($recording->file_format ?: 'mp3')),
                ];
            });
        });

        if ($claim === null || ($claim['already_stored'] ?? false) === true) {
            return;
        }

        try {
            $validatedSource = $this->urlValidator->validateWithResolution($sourceUrl);
        } catch (InvalidArgumentException $e) {
            $this->markFailed($recordingId, 'unsafe_source_url');
            Log::warning('Rejected unsafe recording download URL', [
                'recording_id' => $recordingId,
                'reason' => $e->getMessage(),
                'source' => $this->urlValidator->redactUrlForLog($sourceUrl),
            ]);

            return;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'myconnect-rec-');
        if ($tempPath === false) {
            throw new RuntimeException('Unable to create temporary file for recording ingestion.');
        }

        $maxBytes = (int) config('myconnect.recordings.max_bytes', 52428800);
        $connectTimeout = max(1, (int) config('myconnect.recordings.download_connect_timeout', 5));
        $downloadTimeout = max(2, (int) config('myconnect.recordings.download_timeout', 30));

        if (! defined('CURLOPT_RESOLVE')) {
            throw new RuntimeException('Recording download requires the cURL DNS-pinning capability.');
        }

        try {
            $response = Http::connectTimeout($connectTimeout)
                ->timeout($downloadTimeout)
                ->withOptions([
                    'allow_redirects' => false,
                    'sink' => $tempPath,
                    // Preserve the HTTPS host/SNI while pinning the connection to
                    // addresses that were just allowlist and public-range validated.
                    'curl' => [
                        CURLOPT_RESOLVE => [
                            $validatedSource['host'].':443:'.implode(',', $validatedSource['ips']),
                        ],
                    ],
                ])
                ->get($validatedSource['url']);

            $status = $response->status();
            if ($status >= 300 && $status < 400) {
                $this->markFailed($recordingId, 'unexpected_redirect');
                Log::warning('Rejected HTTP redirect during recording download', [
                    'recording_id' => $recordingId,
                    'status' => $status,
                ]);

                return;
            }

            if ($status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
                $this->markFailed($recordingId, 'provider_http_'.$status);
                Log::warning('Permanent provider client error downloading recording', [
                    'recording_id' => $recordingId,
                    'status' => $status,
                ]);

                return;
            }

            if (! $response->successful()) {
                throw new RuntimeException('Transient provider error downloading recording: HTTP '.$status);
            }

            $contentLength = $response->header('Content-Length');
            if ($contentLength !== null && is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
                $this->markFailed($recordingId, 'file_too_large');

                return;
            }

            clearstatcache(true, $tempPath);
            $sizeBytes = is_file($tempPath) ? (int) filesize($tempPath) : 0;
            if ($sizeBytes <= 0) {
                $this->markFailed($recordingId, 'empty_recording');

                return;
            }

            if ($sizeBytes > $maxBytes) {
                $this->markFailed($recordingId, 'file_too_large');

                return;
            }

            $detected = $this->validateAudioPayload(
                $tempPath,
                (string) ($response->header('Content-Type') ?? ''),
                (string) $claim['file_format'],
            );

            if ($detected === null) {
                $this->markFailed($recordingId, 'invalid_audio_format');

                return;
            }

            [$format, $mimeType] = $detected;
            $storageKey = sprintf('recordings/%s/%d.%s', $claim['branch_segment'], $claim['call_id'], $format);
            $diskName = (string) config('myconnect.recordings.disk', 's3');

            $stream = fopen($tempPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Unable to open temporary recording file for upload.');
            }

            try {
                $putOptions = [
                    'visibility' => 'private',
                    'ContentType' => $mimeType,
                ];

                if (config("filesystems.disks.{$diskName}.driver") === 's3') {
                    $putOptions['ServerSideEncryption'] = 'AES256';
                }

                $uploaded = Storage::disk($diskName)->put($storageKey, $stream, $putOptions);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $uploaded) {
                throw new RuntimeException('Storage disk refused recording upload.');
            }

            $nowUtc = CarbonImmutable::now('UTC');

            BranchScope::withoutBranchScope(function () use (
                $recordingId,
                $storageKey,
                $format,
                $mimeType,
                $sizeBytes,
                $nowUtc,
            ): void {
                DB::transaction(function () use (
                    $recordingId,
                    $storageKey,
                    $format,
                    $mimeType,
                    $sizeBytes,
                    $nowUtc,
                ): void {
                    /** @var Recording|null $recording */
                    $recording = Recording::query()
                        ->whereKey($recordingId)
                        ->lockForUpdate()
                        ->first();

                    if ($recording === null || $recording->status === RecordingStatus::Stored) {
                        return;
                    }

                    $recording->forceFill([
                        'status' => RecordingStatus::Stored,
                        'storage_key' => $storageKey,
                        'file_format' => $format,
                        'mime_type' => $mimeType,
                        'size_bytes' => $sizeBytes,
                        'failure_reason' => null,
                        'stored_at' => $nowUtc,
                    ])->save();
                });
            });
        } catch (ConnectionException $e) {
            throw new RuntimeException('Recording download connection failed: '.$e->getMessage(), 0, $e);
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function markFailed(int $recordingId, string $reason): void
    {
        BranchScope::withoutBranchScope(function () use ($recordingId, $reason): void {
            DB::transaction(function () use ($recordingId, $reason): void {
                /** @var Recording|null $recording */
                $recording = Recording::query()
                    ->whereKey($recordingId)
                    ->lockForUpdate()
                    ->first();

                if ($recording === null || $recording->status === RecordingStatus::Stored) {
                    return;
                }

                $recording->forceFill([
                    'status' => RecordingStatus::Failed,
                    'storage_key' => null,
                    'failure_reason' => substr($reason, 0, 250),
                ])->save();
            });
        });
    }

    private function normalizeFormat(string $format): string
    {
        return strtolower(trim($format)) === 'wav' ? 'wav' : 'mp3';
    }

    /**
     * Validate response Content-Type and inspect file header bytes to confirm genuine audio.
     *
     * @return array{0: string, 1: string}|null
     */
    private function validateAudioPayload(string $path, string $contentTypeHeader, string $hintFormat): ?array
    {
        $mime = strtolower(trim(explode(';', $contentTypeHeader)[0]));
        $allowedMimes = [
            '',
            'audio/mpeg',
            'audio/mp3',
            'audio/wav',
            'audio/x-wav',
            'audio/wave',
            'audio/vnd.wave',
            'application/octet-stream',
        ];

        if (! in_array($mime, $allowedMimes, true)) {
            return null;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        $header = fread($handle, 16);
        fclose($handle);

        if (! is_string($header) || strlen($header) < 4) {
            return null;
        }

        // WAV: RIFF....WAVE
        if (strlen($header) >= 12 && str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WAVE') {
            if ($mime === 'audio/mpeg' || $mime === 'audio/mp3') {
                return null;
            }

            return ['wav', 'audio/wav'];
        }

        // MP3: ID3 tag or MPEG audio frame sync (0xFF 0xE0..0xFF)
        $b0 = ord($header[0]);
        $b1 = ord($header[1]);
        $isMp3Magic = str_starts_with($header, 'ID3') || ($b0 === 0xFF && ($b1 & 0xE0) === 0xE0);

        if ($isMp3Magic) {
            if (in_array($mime, ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'], true)) {
                return null;
            }

            return ['mp3', 'audio/mpeg'];
        }

        // Reject unrecognized binary / HTML / text payloads even if advertised as audio/*
        return null;
    }
}
