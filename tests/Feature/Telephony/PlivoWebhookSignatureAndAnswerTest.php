<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Models\Branch;
use App\Models\Call;
use App\Models\Customer;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Telephony\PlivoV3SignatureValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Plivo\Util\v3SignatureValidation;

uses(RefreshDatabase::class);

function signPlivoRequest(string $method, string $fullUrl, array $params = [], string $token = 'plivo_secret_token_test', ?string $nonce = null): array
{
    $nonce ??= 'nonce-'.bin2hex(random_bytes(8));
    $signature = app(PlivoV3SignatureValidator::class)->computeSignature($method, $fullUrl, $nonce, $token, $params);

    return [
        'X-Plivo-Signature-V3' => $signature,
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ];
}

it('matches official Plivo SDK V3 signature output and rejects tampered, missing, wrong-URL, and untrusted proxy requests', function () {
    $token = 'plivo_secret_token_test';
    config([
        'services.plivo.auth_token' => $token,
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'name' => 'Secret Lead Name', 'phone' => '+919876543210']);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-123',
        'counterparty_phone' => '+919876543210',
    ]);

    $postUrl = "https://api.myconnect.test/webhooks/plivo/outbound/answer?call_id={$call->id}";
    $params = [
        'CallUUID' => 'emp-leg-uuid-1',
        'RequestUUID' => 'req-123',
        'CallStatus' => 'in-progress',
        'Event' => 'StartApp',
    ];
    $nonce = 'nonce-fixed-123';
    $headers = signPlivoRequest('POST', $postUrl, $params, $token, $nonce);

    // Cross-verify against installed Plivo PHP SDK helper (suppressing PHP 8.3 utf8_encode deprecation)
    set_error_handler(fn (int $errno): bool => $errno === E_DEPRECATED);
    try {
        $sdkValid = v3SignatureValidation::validateV3Signature(
            'POST',
            $postUrl,
            $nonce,
            $token,
            $headers['X-Plivo-Signature-V3'],
            $params,
        );
    } finally {
        restore_error_handler();
    }
    expect($sdkValid)->toBeTrue();

    // 1. Invalid signature -> 403 without exposing token
    $invalidRes = $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, [
        'X-Plivo-Signature-V3' => 'forged-signature',
        'X-Plivo-Signature-V3-Nonce' => $nonce,
    ]);
    $invalidRes->assertStatus(403);
    expect($invalidRes->getContent())->not->toContain($token);

    // 2. Missing signature / nonce -> 403
    $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params)->assertStatus(403);
    $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, [
        'X-Plivo-Signature-V3' => $headers['X-Plivo-Signature-V3'],
    ])->assertStatus(403);

    // 3. Modified POST body -> 403
    $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", array_merge($params, [
        'CallUUID' => 'tampered-uuid',
    ]), $headers)->assertStatus(403);

    // 4. Signed for incorrect externally visible URL -> 403
    $wrongUrlHeaders = signPlivoRequest('POST', "https://attacker.example/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, $token, $nonce);
    $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, array_merge($wrongUrlHeaders, [
        'X-Forwarded-Host' => 'attacker.example',
        'X-Forwarded-Proto' => 'https',
    ]))->assertStatus(403);

    // 5. Even when webhook_base_url is null, untrusted X-Forwarded-* headers cannot bypass host/scheme verification
    config(['services.plivo.webhook_base_url' => null, 'app.url' => 'http://localhost']);
    $this->post("http://localhost/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, array_merge($wrongUrlHeaders, [
        'X-Forwarded-Host' => 'attacker.example',
        'X-Forwarded-Proto' => 'https',
    ]))->assertStatus(403);
});

it('serves valid Plivo XML with server-resolved customer number on GET and POST /answer and safely handles duplicates and destination tampering', function () {
    $token = 'plivo_secret_token_test';
    config([
        'services.plivo.auth_token' => $token,
        'services.plivo.outbound_number' => '+918012345678',
        'services.plivo.webhook_base_url' => 'https://api.myconnect.test',
    ]);

    $branch = Branch::factory()->create();
    $emp = User::factory()->employee()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'name' => 'Confidential Customer', 'phone' => '+919876543210']);
    $call = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'customer_id' => $customer->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Connecting,
        'provider_request_uuid' => 'req-xml-1',
        'counterparty_phone' => '+919876543210',
    ]);

    // 1. Valid POST answer returns Dial XML with callerId and server-resolved customer phone (no CRM data)
    $postUrl = "https://api.myconnect.test/webhooks/plivo/outbound/answer?call_id={$call->id}";
    $params = [
        'CallUUID' => 'emp-leg-xml-1',
        'RequestUUID' => 'req-xml-1',
        'CallStatus' => 'in-progress',
        'Event' => 'StartApp',
    ];
    $postHeaders = signPlivoRequest('POST', $postUrl, $params, $token);

    $res = $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, $postHeaders);
    $res->assertStatus(200);
    expect($res->headers->get('Content-Type'))->toContain('application/xml');

    $xmlBody = $res->getContent();
    expect($xmlBody)
        ->toContain('<Dial')
        ->toContain('callerId="+918012345678"')
        ->toContain("action=\"https://api.myconnect.test/webhooks/plivo/outbound/dial-action?call_id={$call->id}\"")
        ->toContain("callbackUrl=\"https://api.myconnect.test/webhooks/plivo/outbound/dial-callback?call_id={$call->id}\"")
        ->toContain('<Number>+919876543210</Number>')
        ->not->toContain('Confidential Customer');

    // Employee answering must NOT mark customer answered or require disposition
    $fresh = $call->fresh();
    expect($fresh->employee_leg_uuid)->toBe('emp-leg-xml-1')
        ->and($fresh->status)->toBe(CallStatus::Connecting)
        ->and($fresh->answered_at)->toBeNull()
        ->and($fresh->disposition_required)->toBeFalse();

    // 2. Legitimate retry after lost HTTP XML response before B-leg started re-serves deterministic Dial XML cleanly
    $retryHeaders = signPlivoRequest('POST', $postUrl, $params, $token);
    $retryRes = $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, $retryHeaders);
    $retryRes->assertStatus(200);
    expect($retryRes->getContent())->toContain('<Dial')
        ->and($retryRes->getContent())->toContain('<Number>+919876543210</Number>')
        ->and(WebhookEvent::count())->toBe(1);

    // Once customer leg progression exists (e.g., B-leg answered/ended), duplicate answer returns Hangup XML
    $call->forceFill(['customer_leg_uuid' => 'cust-leg-xml-1', 'status' => CallStatus::Answered])->save();
    $dupHeaders = signPlivoRequest('POST', $postUrl, $params, $token);
    $dupRes = $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $params, $dupHeaders);
    $dupRes->assertStatus(200);
    expect($dupRes->getContent())->toContain('<Hangup')
        ->and($dupRes->getContent())->not->toContain('<Dial')
        ->and(WebhookEvent::count())->toBe(1);

    // 3. Signed GET answer route works cleanly for another call
    $call2 = Call::factory()->create([
        'branch_id' => $branch->id,
        'employee_id' => $emp->id,
        'direction' => CallDirection::Outbound,
        'status' => CallStatus::Reserved,
        'counterparty_phone' => '+919811122233',
    ]);
    $getUrl = "https://api.myconnect.test/webhooks/plivo/outbound/answer?call_id={$call2->id}&CallUUID=emp-leg-get-2&CallStatus=in-progress";
    $getHeaders = signPlivoRequest('GET', $getUrl, [], $token);
    $getRes = $this->get("/webhooks/plivo/outbound/answer?call_id={$call2->id}&CallUUID=emp-leg-get-2&CallStatus=in-progress", $getHeaders);
    $getRes->assertStatus(200);
    expect($getRes->getContent())->toContain('<Number>+919811122233</Number>');

    // 4. Explicit destination manipulation attempt rejected with 403 even if validly signed
    $tamperedParams = array_merge($params, ['destination' => '+919999999999']);
    $tamperedHeaders = signPlivoRequest('POST', $postUrl, $tamperedParams, $token);
    $this->post("/webhooks/plivo/outbound/answer?call_id={$call->id}", $tamperedParams, $tamperedHeaders)
        ->assertStatus(403);
});
