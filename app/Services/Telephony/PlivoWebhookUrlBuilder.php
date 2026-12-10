<?php

namespace App\Services\Telephony;

use App\Exceptions\PlivoDefinitiveFailureException;
use App\Models\Call;

class PlivoWebhookUrlBuilder
{
    /**
     * Resolve the externally visible base URL for Plivo callbacks.
     *
     * @throws PlivoDefinitiveFailureException
     */
    public function baseUrl(bool $requireHttps = true): string
    {
        $rawBase = trim((string) (config('services.plivo.webhook_base_url') ?: config('app.url')));

        if ($rawBase === '') {
            throw new PlivoDefinitiveFailureException(
                'A public HTTPS base URL (PLIVO_WEBHOOK_BASE_URL or APP_URL) is required for live Plivo calls.',
                'invalid_webhook_base_url',
            );
        }

        $parsed = parse_url($rawBase);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            throw new PlivoDefinitiveFailureException(
                'Plivo webhook base URL must include a valid scheme and hostname.',
                'invalid_webhook_base_url',
            );
        }

        if ($requireHttps && $scheme !== 'https') {
            throw new PlivoDefinitiveFailureException(
                'Live Plivo webhook URLs must use HTTPS with a valid public hostname.',
                'insecure_webhook_base_url',
            );
        }

        return rtrim($rawBase, '/');
    }

    public function answerUrl(Call $call, bool $requireHttps = true): string
    {
        return $this->buildUrl('/webhooks/plivo/outbound/answer', $call->id, $requireHttps);
    }

    public function ringUrl(Call $call, bool $requireHttps = true): string
    {
        return $this->buildUrl('/webhooks/plivo/outbound/ring', $call->id, $requireHttps);
    }

    public function hangupUrl(Call $call, bool $requireHttps = true): string
    {
        return $this->buildUrl('/webhooks/plivo/outbound/hangup', $call->id, $requireHttps);
    }

    public function dialActionUrl(Call $call, ?bool $requireHttps = null): string
    {
        $https = $requireHttps ?? (bool) config('services.plivo.live_enabled', false);

        return $this->buildUrl('/webhooks/plivo/outbound/dial-action', $call->id, $https);
    }

    public function dialCallbackUrl(Call $call, ?bool $requireHttps = null): string
    {
        $https = $requireHttps ?? (bool) config('services.plivo.live_enabled', false);

        return $this->buildUrl('/webhooks/plivo/outbound/dial-callback', $call->id, $https);
    }

    public function inboundExtensionUrl(Call $call, bool $timeout = false, ?bool $requireHttps = null): string
    {
        $https = $requireHttps ?? (bool) config('services.plivo.live_enabled', false);
        $url = $this->buildUrl('/webhooks/plivo/inbound/extension', $call->id, $https);

        return $timeout ? $url.'&ivr_timeout=1' : $url;
    }

    public function inboundDialResultUrl(Call $call, ?bool $requireHttps = null): string
    {
        $https = $requireHttps ?? (bool) config('services.plivo.live_enabled', false);

        return $this->buildUrl('/webhooks/plivo/inbound/dial-result', $call->id, $https);
    }

    public function inboundDialCallbackUrl(Call $call, ?bool $requireHttps = null): string
    {
        $https = $requireHttps ?? (bool) config('services.plivo.live_enabled', false);

        return $this->buildUrl('/webhooks/plivo/inbound/dial-callback', $call->id, $https);
    }

    public function recordingUrl(Call $call, ?bool $requireHttps = null): string
    {
        $https = $requireHttps ?? (bool) config('services.plivo.live_enabled', false);

        return $this->buildUrl('/webhooks/plivo/recording', $call->id, $https);
    }

    private function buildUrl(string $path, int $callId, bool $requireHttps): string
    {
        return $this->baseUrl($requireHttps).$path.'?call_id='.$callId;
    }
}
