<?php

namespace App\Services\Telephony;

use App\Contracts\PlivoClient;
use App\Exceptions\PlivoAmbiguousFailureException;
use App\Exceptions\PlivoDefinitiveFailureException;
use App\Models\Call;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Facades\Log;
use Plivo\Authentication\BasicAuth;
use Plivo\Exceptions\PlivoRequestException;
use Plivo\Exceptions\PlivoResponseException;
use Plivo\Exceptions\PlivoValidationException;
use Plivo\HttpClients\PlivoGuzzleHttpClient;
use Plivo\Resources\Call\CallInterface;

/**
 * Production Plivo Voice REST API adapter using plivo/plivo-php.
 *
 * Uses NonRetryingPlivoBaseClient so non-idempotent `POST /Call/` requests execute at
 * most once per StartPlivoCall job even on HTTP 5xx or timeout responses.
 */
class LivePlivoClient implements PlivoClient
{
    public function __construct(
        private readonly PlivoWebhookUrlBuilder $urlBuilder,
        private readonly ?GuzzleClient $guzzleClientOverride = null,
    ) {}

    public function initiateOutboundCall(Call $call, string $employeePhone, string $customerPhone): ?string
    {
        if (! (bool) config('services.plivo.live_enabled', false)) {
            return null;
        }

        [$authId, $authToken, $outboundNumber] = $this->requireLiveCredentials();

        $from = $this->normalizeNumberForRest($outboundNumber);
        $to = $this->normalizeNumberForRest($employeePhone);

        if ($from === '' || $to === '' || $from === $to) {
            throw new PlivoDefinitiveFailureException(
                'Invalid Plivo caller ID or employee destination number.',
                'invalid_call_parties',
            );
        }

        $answerUrl = $this->urlBuilder->answerUrl($call);
        $ringUrl = $this->urlBuilder->ringUrl($call);
        $hangupUrl = $this->urlBuilder->hangupUrl($call);

        $callsResource = $this->buildCallsResource($authId, $authToken);

        try {
            $response = $callsResource->create($from, [$to], $answerUrl, [
                'answer_method' => 'POST',
                'ring_url' => $ringUrl,
                'ring_method' => 'POST',
                'hangup_url' => $hangupUrl,
                'hangup_method' => 'POST',
                'ring_timeout' => max(5, (int) config('services.plivo.ring_timeout', 30)),
                'time_limit' => max(60, (int) config('services.plivo.dial_time_limit', 3600)),
            ]);
        } catch (PlivoValidationException) {
            Log::warning('Plivo call initiation validation rejection', [
                'call_id' => $call->id,
                'error_code' => 'plivo_validation_error',
            ]);

            throw new PlivoDefinitiveFailureException(
                'Plivo validation rejected the outbound call request.',
                'plivo_validation_error',
            );
        } catch (PlivoResponseException $e) {
            $statusCode = (int) $e->getStatusCode();

            if ($statusCode >= 400 && $statusCode < 500 && $statusCode !== 429) {
                Log::warning('Plivo call initiation rejected by provider', [
                    'call_id' => $call->id,
                    'http_status' => $statusCode,
                ]);

                throw new PlivoDefinitiveFailureException(
                    "Plivo rejected outbound call initiation with HTTP {$statusCode}.",
                    "plivo_http_{$statusCode}",
                );
            }

            Log::error('Plivo call initiation received ambiguous HTTP response', [
                'call_id' => $call->id,
                'http_status' => $statusCode,
            ]);

            throw new PlivoAmbiguousFailureException(
                "Plivo returned transient/ambiguous HTTP {$statusCode}.",
                "plivo_http_{$statusCode}",
            );
        } catch (PlivoRequestException|TransferException) {
            Log::error('Plivo call initiation network or timeout failure', [
                'call_id' => $call->id,
                'error_code' => 'plivo_network_or_timeout',
            ]);

            throw new PlivoAmbiguousFailureException(
                'Plivo request failed due to network error or timeout.',
                'plivo_network_or_timeout',
            );
        } catch (\Throwable $e) {
            Log::error('Unexpected Plivo call initiation failure', [
                'call_id' => $call->id,
                'exception_class' => $e::class,
            ]);

            throw new PlivoAmbiguousFailureException(
                'Unexpected error during Plivo outbound call initiation.',
                'plivo_unexpected_error',
            );
        }

        $requestUuid = trim((string) $response->getRequestUuid());
        if ($requestUuid === '') {
            Log::error('Plivo call initiation response lacked request_uuid', [
                'call_id' => $call->id,
            ]);

            throw new PlivoAmbiguousFailureException(
                'Plivo response did not include a request_uuid.',
                'plivo_missing_request_uuid',
            );
        }

        return $requestUuid;
    }

    /**
     * Query Plivo Call CDR endpoint when a provider leg UUID is already known to verify
     * whether Plivo reports a terminal state (`completed`, `busy`, `no-answer`, `failed`, `cancel`).
     */
    public function fetchKnownLegTerminalStatus(Call $call): ?string
    {
        if (! (bool) config('services.plivo.live_enabled', false)) {
            return null;
        }

        $legUuid = $call->employee_leg_uuid ?? $call->customer_leg_uuid;
        if ($legUuid === null || trim($legUuid) === '') {
            return null;
        }

        [$authId, $authToken] = $this->requireLiveCredentials();
        $callsResource = $this->buildCallsResource($authId, $authToken);

        try {
            $remoteCall = $callsResource->get($legUuid);
            $callState = strtolower((string) ($remoteCall->callState ?? $remoteCall->call_state ?? ''));

            if (in_array($callState, ['completed', 'busy', 'no-answer', 'failed', 'cancel', 'canceled', 'timeout'], true)) {
                return $callState;
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to verify Plivo leg state via CDR lookup', [
                'call_id' => $call->id,
                'exception_class' => $e::class,
            ]);
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function requireLiveCredentials(): array
    {
        $authId = trim((string) config('services.plivo.auth_id'));
        $authToken = trim((string) config('services.plivo.auth_token'));
        $outboundNumber = trim((string) config('services.plivo.outbound_number'));

        if ($authId === '' || $authToken === '' || $outboundNumber === '') {
            throw new PlivoDefinitiveFailureException(
                'Incomplete Plivo live configuration (PLIVO_AUTH_ID, PLIVO_AUTH_TOKEN, PLIVO_OUTBOUND_NUMBER).',
                'incomplete_live_configuration',
            );
        }

        return [$authId, $authToken, $outboundNumber];
    }

    private function buildCallsResource(string $authId, string $authToken): CallInterface
    {
        $connectTimeout = max(1, (int) config('services.plivo.connect_timeout', 5));
        $requestTimeout = max(2, (int) config('services.plivo.request_timeout', 10));

        $guzzle = $this->guzzleClientOverride ?? new GuzzleClient([
            'connect_timeout' => $connectTimeout,
            'timeout' => $requestTimeout,
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        $baseClient = new NonRetryingPlivoBaseClient($authId, $authToken);
        $baseClient->setHttpClientHandler(
            new PlivoGuzzleHttpClient($guzzle, new BasicAuth($authId, $authToken))
        );
        $baseClient->setTimeout($requestTimeout);

        return new CallInterface($baseClient, $authId);
    }

    private function normalizeNumberForRest(string $e164): string
    {
        return ltrim(trim($e164), '+');
    }
}
