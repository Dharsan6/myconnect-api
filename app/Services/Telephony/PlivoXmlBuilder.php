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

        $this->appendConsentVerifiedRecordTag($response, $call);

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

    private function appendConsentVerifiedRecordTag(Response $response, Call $call): void
    {
        if (! (bool) config('services.plivo.recording_enabled', false)) {
            return;
        }

        // Require explicit confirmation that recording notice/consent policy is satisfied.
        if (! (bool) config('services.plivo.recording_consent_confirmed', false)) {
            return;
        }

        $format = strtolower((string) config('services.plivo.recording_format', 'mp3')) === 'wav'
            ? 'wav'
            : 'mp3';

        $response->addRecord([
            'action' => $this->urlBuilder->recordingUrl($call),
            'method' => 'POST',
            'redirect' => 'false',
            'recordSession' => 'true',
            'startOnDialAnswer' => 'true',
            'fileFormat' => $format,
            'callbackUrl' => $this->urlBuilder->recordingUrl($call),
            'callbackMethod' => 'POST',
        ]);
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

    public function inboundIvrPrompt(Call $call, string $promptText): string
    {
        $response = new Response();

        $getInput = $response->addGetInput([
            'action' => $this->urlBuilder->inboundExtensionUrl($call),
            'method' => 'POST',
            'inputType' => 'dtmf',
            'executionTimeout' => '10',
            'digitEndTimeout' => '3',
            'finishOnKey' => '#',
            'numDigits' => '6',
            'redirect' => 'true',
        ]);

        $getInput->addSpeak($promptText);

        // If caller provides no DTMF digits before executionTimeout, route cleanly to timeout fallback
        $response->addRedirect(
            $this->urlBuilder->inboundExtensionUrl($call, timeout: true),
            ['method' => 'POST'],
        );

        return (string) $response->toXML(true);
    }

    public function inboundDialEmployee(Call $call, string $callerId, string $employeePhone): string
    {
        $response = new Response();

        $this->appendConsentVerifiedRecordTag($response, $call);

        $dial = $response->addDial([
            'callerId' => $callerId,
            'timeout' => (string) max(5, (int) config('services.plivo.inbound_dial_timeout', 25)),
            'timeLimit' => (string) max(60, (int) config('services.plivo.dial_time_limit', 3600)),
            'redirect' => 'false',
            'action' => $this->urlBuilder->inboundDialResultUrl($call),
            'method' => 'POST',
            'callbackUrl' => $this->urlBuilder->inboundDialCallbackUrl($call),
            'callbackMethod' => 'POST',
        ]);

        $dial->addNumber($employeePhone);

        return (string) $response->toXML(true);
    }

    public function inboundSpeakAndHangup(string $message): string
    {
        $response = new Response();
        $response->addSpeak($message);
        $response->add(new Hangup());

        return (string) $response->toXML(true);
    }
}
