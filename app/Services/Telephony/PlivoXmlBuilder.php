<?php

namespace App\Services\Telephony;

use App\Models\Call;
use Plivo\XML\Hangup;
use Plivo\XML\Response;

/**
 * Generates Plivo XML responses using the installed Plivo SDK XML builders.
 */
class PlivoXmlBuilder
{
    public function __construct(
        private readonly PlivoWebhookUrlBuilder $urlBuilder,
    ) {}

    public function dialCustomer(Call $call, string $callerId, string $customerPhone): string
    {
        $response = new Response();

        $dial = $response->addDial([
            'callerId' => $callerId,
            'timeout' => (string) max(5, (int) config('services.plivo.dial_timeout', 30)),
            'timeLimit' => (string) max(60, (int) config('services.plivo.dial_time_limit', 3600)),
            'redirect' => 'false',
            'action' => $this->urlBuilder->dialActionUrl($call),
            'method' => 'POST',
            'callbackUrl' => $this->urlBuilder->dialCallbackUrl($call),
            'callbackMethod' => 'POST',
        ]);

        $dial->addNumber($customerPhone);

        return (string) $response->toXML(true);
    }

    public function hangup(): string
    {
        $response = new Response();
        $response->add(new Hangup());

        return (string) $response->toXML(true);
    }

    public function emptyResponse(): string
    {
        $response = new Response();

        return (string) $response->toXML(true);
    }
}
