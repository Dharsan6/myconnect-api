<?php

namespace App\Services\Telephony;

use Plivo\BaseClient;
use Plivo\Http\PlivoRequest;
use Plivo\Http\PlivoResponse;

/**
 * Custom BaseClient that disables plivo/plivo-php's automatic HTTP 5xx retries on voice
 * endpoints (`VOICE_BASE_API_FALLBACK_URL_*`) because `POST /Account/{auth_id}/Call/` is
 * non-idempotent and automatic retries on ambiguous 5xx responses risk duplicate phone calls.
 */
class NonRetryingPlivoBaseClient extends BaseClient
{
    public function sendRequest(PlivoRequest $request, $url = null): PlivoResponse
    {
        [$resolvedUrl, $method, $headers, $body] = $this->prepareRequestMessage($request, $url);

        if (static::$isVoiceRequest) {
            $resolvedUrl = self::VOICE_BASE_API_URL.$request->getUrl();
        } elseif (static::$isLookupRequest) {
            $resolvedUrl = self::LOOKUP_API_BASE_URL.$request->getUrl();
        } elseif (static::$isZentrunkRequest) {
            $resolvedUrl = self::ZENTRUNK_BASE_API_URL.$request->getUrl();
        }

        $timeout = $this->timeout ?: static::DEFAULT_REQUEST_TIMEOUT;

        $plivoResponse = $this->httpClientHandler->send_request(
            $resolvedUrl,
            $method,
            $body,
            $headers,
            $timeout,
            $request,
        );

        static::$requestCount++;
        static::$isVoiceRequest = false;
        static::$isLookupRequest = false;
        static::$isZentrunkRequest = false;
        static::$voiceRetryCount = 0;

        return $plivoResponse;
    }
}
