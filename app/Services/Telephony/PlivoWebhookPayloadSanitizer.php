<?php

namespace App\Services\Telephony;

use App\Support\PhoneMasker;
use Illuminate\Http\Request;

/**
 * Minimizes persisted personal data in `webhook_events.payload`.
 *
 * Retains Plivo correlation UUIDs, call status/hangup metadata, durations, and masked
 * endpoint summaries while stripping raw customer/employee phone numbers and arbitrary fields.
 */
class PlivoWebhookPayloadSanitizer
{
    /**
     * @var list<string>
     */
    private const ALLOWED_KEYS = [
        'CallUUID',
        'RequestUUID',
        'ALegRequestUUID',
        'ALegUUID',
        'DialALegUUID',
        'DialBLegUUID',
        'Event',
        'CallStatus',
        'DialAction',
        'DialStatus',
        'DialBLegStatus',
        'DialRingStatus',
        'Duration',
        'BillDuration',
        'DialBLegDuration',
        'DialBLegBillDuration',
        'HangupCause',
        'RecordingID',
        'recording_id',
        'RecordingDuration',
        'RecordingDurationMs',
        'RecordingFormat',
        'file_format',
        'DialHangupCause',
        'DialBLegHangupCauseName',
        'DialBLegHangupCauseCode',
        'HangupSource',
        'DialBLegHangupSource',
        'Direction',
        'Machine',
        'SessionStart',
        'AnswerTime',
        'StartTime',
        'EndTime',
        'Digits',
        'ivr_timeout',
    ];

    /**
     * @return array<string, mixed>
     */
    public function sanitize(Request $request, string $handler): array
    {
        $input = array_merge($request->query->all(), $request->request->all());
        $sanitized = [
            'handler' => $handler,
            'call_id' => $request->query('call_id') ?? ($input['call_id'] ?? null),
        ];

        foreach (self::ALLOWED_KEYS as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== '') {
                $sanitized[$key] = (string) $input[$key];
            }
        }

        // Mask phone numbers if present so raw customer/employee numbers are not persisted in event logs
        foreach (['From', 'To', 'DialBLegFrom', 'DialBLegTo'] as $phoneKey) {
            if (! empty($input[$phoneKey])) {
                $sanitized[$phoneKey.'_masked'] = PhoneMasker::mask((string) $input[$phoneKey]);
            }
        }

        return $sanitized;
    }

    /**
     * Compute a stable deduplication key using provider identifiers and event semantics.
     *
     * @param  array<string, mixed>  $payload
     */
    public function uniqueKey(string $handler, array $payload): string
    {
        $callRef = $payload['CallUUID']
            ?? $payload['DialALegUUID']
            ?? $payload['RequestUUID']
            ?? $payload['call_id']
            ?? 'unknown';

        $key = match ($handler) {
            'ring' => sprintf(
                'plivo:ring:%s:%s',
                $callRef,
                strtolower((string) ($payload['CallStatus'] ?? $payload['Event'] ?? 'ringing')),
            ),
            'answer' => sprintf('plivo:answer:%s', $callRef),
            'hangup' => sprintf(
                'plivo:hangup:%s:%s:%s',
                $callRef,
                strtolower((string) ($payload['CallStatus'] ?? 'completed')),
                strtolower((string) ($payload['HangupCause'] ?? 'none')),
            ),
            'dial-callback' => sprintf(
                'plivo:dial-callback:%s:%s:%s:%s',
                $payload['DialALegUUID'] ?? $callRef,
                $payload['DialBLegUUID'] ?? 'none',
                strtolower((string) ($payload['DialAction'] ?? $payload['Event'] ?? 'event')),
                strtolower((string) ($payload['DialBLegStatus'] ?? 'unknown')),
            ),
            'dial-action' => sprintf(
                'plivo:dial-action:%s:%s:%s',
                $payload['DialALegUUID'] ?? $callRef,
                $payload['DialBLegUUID'] ?? 'none',
                strtolower((string) ($payload['DialStatus'] ?? 'completed')),
            ),
            'inbound-answer' => sprintf('plivo:inbound:answer:%s', $callRef),
            'inbound-extension' => sprintf(
                'plivo:inbound:extension:%s:%s:%s',
                $callRef,
                (string) ($payload['Digits'] ?? ($payload['ivr_timeout'] ?? 'none')),
                (string) ($payload['attempt'] ?? '0'),
            ),
            'inbound-dial-callback' => sprintf(
                'plivo:inbound:dial-callback:%s:%s:%s:%s',
                $payload['DialALegUUID'] ?? $callRef,
                $payload['DialBLegUUID'] ?? 'none',
                strtolower((string) ($payload['DialAction'] ?? $payload['Event'] ?? 'event')),
                strtolower((string) ($payload['DialBLegStatus'] ?? 'unknown')),
            ),
            'inbound-dial-result' => sprintf(
                'plivo:inbound:dial-result:%s:%s:%s',
                $payload['DialALegUUID'] ?? $callRef,
                $payload['DialBLegUUID'] ?? 'none',
                strtolower((string) ($payload['DialStatus'] ?? 'completed')),
            ),
            'inbound-hangup' => sprintf(
                'plivo:inbound:hangup:%s:%s:%s',
                $callRef,
                strtolower((string) ($payload['CallStatus'] ?? 'completed')),
                strtolower((string) ($payload['HangupCause'] ?? 'none')),
            ),
            'recording' => sprintf(
                'plivo:recording:%s:%s',
                (string) ($payload['RecordingID'] ?? $payload['recording_id'] ?? 'unknown'),
                $callRef,
            ),
            default => sprintf('plivo:%s:%s', $handler, sha1(json_encode($payload) ?: $handler)),
        };

        if (strlen($key) > 191) {
            return 'plivo:'.$handler.':'.hash('sha256', $key);
        }

        return $key;
    }
}
