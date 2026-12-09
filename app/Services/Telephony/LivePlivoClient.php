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
use Plivo\RestClient;

/**
 * Production Plivo Voice REST API adapter using plivo/plivo-php.
 *
 * Initiates the employee leg first (`to = employee registered phone`) and supplies
 * HTTPS webhooks so Plivo connects the customer leg only after the employee answers.
 */
class LivePlivoClient implements PlivoClient
{
    public function __construct(
        private readonly PlivoWebhookUrlBuilder $urlBuilder,
        private readonly ?RestClient $restClientOverride = null,
    ) {}

    public function initiateOutboundCall(Call $call, string $employeePhone, string $customerPhone): ?string
    {
        if (! (bool) config('services.plivo.live_enabled', false)) {
            return null;
        }

        $authId = trim((string) config('services.plivo.auth_id'));
        $authToken = trim((string) config('services.plivo.auth_token'));
        $outboundNumber = trim((string) config('services.plivo.outbound_number'));

        if ($authId === '' || $authToken === '' || $outboundNumber === '') {
            throw new PlivoDefinitiveFailureException(
                'Incomplete Plivo live configuration (PLIVO_AUTH_ID, PLIVO_AUTH_TOKEN, PLIVO_OUTBOUND_NUMBER).',
                'incomplete_live_configuration',
            );
        }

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

        $client = $this->buildRestClient($authId, $authToken);

        try {
            $response = $client->calls->create($from, [$to], $answerUrl, [
                'answer_method' => 'POST',
                'ring_url' => $ringUrl,
                'ring_method' => 'POST',
                'hangup_url' => $hangupUrl,
                'hangup_method' => 'POST',
                'ring_timeout' => max(5, (int) config('services.plivo.ring_timeout', 30)),
                'time_limit' => max(60, (int) config('services.plivo.dial_time_limit', 3600)),
            ]);
        } catch (PlivoValidationException $e) {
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
        } catch (PlivoRequestException|TransferException $e) {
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

    private function buildRestClient(string $authId, string $authToken): RestClient
    {
        if ($this->restClientOverride !== null) {
            return $this->restClientOverride;
        }

        $connectTimeout = max(1, (int) config('services.plivo.connect_timeout', 5));
        $requestTimeout = max(2, (int) config('services.plivo.request_timeout', 10));

        $restClient = new RestClient($authId, $authToken);
        $guzzle = new GuzzleClient([
            'connect_timeout' => $connectTimeout,
            'timeout' => $requestTimeout,
            'http_errors' => false,
        ]);

        $restClient->client->setHttpClientHandler(
            new PlivoGuzzleHttpClient($guzzle, new BasicAuth($authId, $authToken))
        );
        $restClient->client->setTimeout($requestTimeout);

        return $restClient;
    }

    private function normalizeNumberForRest(string $e164): string
    {
        return ltrim(trim($e164), '+');
    }
}
