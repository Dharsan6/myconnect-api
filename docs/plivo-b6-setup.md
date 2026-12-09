# MY CONNECT — Plivo Telephony Setup & Operations Guide (B6)

> **Security notice:** Keep `PLIVO_LIVE_ENABLED=false` during local development and automated testing. Never commit `.env`, Plivo Auth IDs, Auth Tokens, or real customer/employee phone numbers to Git.

---

## 1. Create and Configure a Plivo Account

1. Sign up for a Plivo Console account at `https://console.plivo.com/`.
2. Enable two-factor authentication (2FA) on the main account.
3. For team development, consider creating a dedicated Plivo Subaccount for staging vs production isolation, or keep strict environment separation for Auth ID and Auth Token pairs.

## 2. Telephone Number Availability & Indian KYC Requirements

1. In the Plivo Console, navigate to **Phone Numbers -> Buy Numbers** and filter by country (`IN` for India, or the country matching your test numbers) and **Voice** capability.
2. **India Compliance / KYC:** Indian virtual numbers (`DID`s) and commercial calling require KYC regulatory compliance documentation (business registration, address proof, authorized signatory ID, and end-user consent/purpose declaration per DOT/TRAI rules) before Plivo activates commercial Voice DIDs.
3. Do not purchase paid numbers or submit KYC from automated scripts. Complete verification manually in the Plivo Console only when ready for live testing.

## 3. Configure Authorized Inbound and Outbound Numbers

Set the purchased/authorized E.164 numbers in `.env` (never in `.env.example` or committed files):

```dotenv
PLIVO_OUTBOUND_NUMBER=<+91_OR_E164_OUTBOUND_NUMBER>
PLIVO_INBOUND_NUMBER=<+91_OR_E164_INBOUND_NUMBER>
```

The backend sets `PLIVO_OUTBOUND_NUMBER` as both the Voice API `from` caller ID (employee leg) and `<Dial callerId="...">` (customer leg).

## 4. Verify Test Phone Numbers (Trial Accounts)

If operating on a Plivo Trial account:

1. Navigate to **Phone Numbers -> Sandbox / Verified Caller IDs** in Plivo Console.
2. Add and OTP-verify:
   - Your test **employee** phone number (mapped to `DEMO_EMPLOYEE_101_PHONE` or employee's `registered_phone`).
   - Your test **customer** phone number.
3. Trial accounts can only place calls to verified numbers until upgraded with KYC/billing.

## 5. Locate API Credentials

1. Open **Plivo Console -> Overview / Account**.
2. Copy:
   - **Auth ID** (`MA...`)
   - **Auth Token** (store securely; never log or share in chat).

## 6. Configure Local Environment Variables Securely

Update your local untracked `.env` file using placeholders below:

```dotenv
PLIVO_LIVE_ENABLED=false
PLIVO_AUTH_ID=<YOUR_PLIVO_AUTH_ID>
PLIVO_AUTH_TOKEN=<YOUR_PLIVO_AUTH_TOKEN>
PLIVO_INBOUND_NUMBER=<+91XXXXXXXXXX>
PLIVO_OUTBOUND_NUMBER=<+91YYYYYYYYYY>
PLIVO_WEBHOOK_BASE_URL=https://<YOUR_PUBLIC_HTTPS_HOST>
PLIVO_CONNECT_TIMEOUT=5
PLIVO_REQUEST_TIMEOUT=10
PLIVO_RING_TIMEOUT=30
PLIVO_DIAL_TIMEOUT=30
PLIVO_DIAL_TIME_LIMIT=3600
APP_TRUSTED_PROXIES=
```

Also ensure seeded employee phones match your verified test handset before seeding or testing:

```dotenv
DEMO_EMPLOYEE_101_PHONE=<+91_TEST_EMPLOYEE_PHONE>
```

## 7. Expose the Backend via a Public HTTPS Endpoint

Plivo cannot reach `http://localhost`. During controlled local testing, expose the Nginx HTTP port (`80`) over HTTPS using a tunnel such as Cloudflare Tunnel or ngrok:

```bash
# Example with Cloudflare Tunnel
cloudflared tunnel --url http://localhost:80

# Or ngrok
ngrok http 80
```

Copy the assigned `https://<public-host>` URL into `.env`:

```dotenv
PLIVO_WEBHOOK_BASE_URL=https://<public-host>
```

> **Proxy & Signature Security:** `PlivoV3SignatureValidator` uses `PLIVO_WEBHOOK_BASE_URL` directly when set so untrusted `X-Forwarded-Host` or `X-Forwarded-Proto` headers cannot spoof the signed URL. Only set `APP_TRUSTED_PROXIES` to known reverse-proxy IPs/CIDRs in production.

## 8. Required Webhook URLs and HTTP Methods

No manual Plivo XML Application URL setup is required for **outbound** calls because `LivePlivoClient` passes signed HTTPS URLs dynamically per call request and `<Dial>` XML:

| Callback | Route Path | HTTP Methods | Sync / Async | Purpose |
|---|---|---|---|---|
| Employee Answer | `/webhooks/plivo/outbound/answer` | `GET`, `POST` | Synchronous (`application/xml`) | Authenticates A-leg answer and returns `<Dial><Number>...</Number></Dial>` XML |
| Employee Ring | `/webhooks/plivo/outbound/ring` | `POST` | Async (`ProcessPlivoWebhookEvent`) | Advances `reserved` -> `connecting`, records `employee_leg_uuid` |
| Employee Hangup | `/webhooks/plivo/outbound/hangup` | `POST` | Async (`ProcessPlivoWebhookEvent`) | Reconciles A-leg completion (`unanswered` if customer never picked up, or `ended` if connected) |
| Dial Live Events | `/webhooks/plivo/outbound/dial-callback` | `POST` | Async (`ProcessPlivoWebhookEvent`) | Handles `DialAction=ring\|answer\|connected\|hangup` for customer B-leg |
| Dial Completion | `/webhooks/plivo/outbound/dial-action` | `POST` | Sync XML (`<Response/>`) + Async job | Records final `<Dial>` `DialStatus`, `DialBLegUUID`, and duration |

All 5 routes enforce Plivo **V3 HMAC-SHA256** verification (`X-Plivo-Signature-V3`, `X-Plivo-Signature-V3-Nonce`) via `VerifyPlivoSignature`. Invalid/missing signatures return HTTP `403 FORBIDDEN`.

## 9. Enable Live Provider Mode Safely

1. Ensure the `worker` container is running (`docker compose ps`) and restart queue workers after `.env` changes:
   ```bash
   docker compose restart worker app
   ```
2. Set in `.env`:
   ```dotenv
   PLIVO_LIVE_ENABLED=true
   ```
3. Clear config cache if cached (`docker compose exec app php artisan config:clear`).
4. Double-check `PLIVO_WEBHOOK_BASE_URL` starts with `https://`. `LivePlivoClient` rejects non-HTTPS URLs before dialing.

## 10. Perform the First Controlled Test Call

1. Reserve a call via `POST /api/v1/calls` with a Sanctum bearer token (`lead_id`, `follow_up_id`, or verified test customer `phone`).
2. Confirm HTTP `201` with `status: "reserved"`.
3. Answer the employee handset when `PLIVO_OUTBOUND_NUMBER` rings.
4. Answer the customer test handset when Plivo bridges `<Dial>`.
5. Speak briefly across both phones, then hang up.
6. Confirm `GET /api/v1/calls/{id}` shows `status: "ended"`, non-null `answered_at`, `ended_at`, `duration_seconds`, and `disposition_required: true`.
7. Confirm a second `POST /api/v1/calls` fails with `409 DISPOSITION_REQUIRED`.
8. Submit `PUT /api/v1/calls/{id}/disposition` and confirm new calls succeed again.
9. Run a second test where the employee answers (or ignores) and the **customer does not answer** — confirm terminal status is `unanswered`, `disposition_required` is `false`, and the employee is not blocked.

## 11. Inspect Employee-Leg and Customer-Leg Results

Inspect sanitized webhook logs and call state without exposing raw PII:

```bash
docker compose exec app php artisan tinker --execute="
  echo json_encode([
    'calls' => \App\Models\Call::withoutGlobalScopes()->latest('id')->take(5)->get(['id','status','initiation_state','initiation_error_code','answered_at','ended_at','duration_seconds','disposition_required']),
    'webhook_events' => \App\Models\WebhookEvent::latest('id')->take(10)->get(['id','unique_key','processed_at','created_at']),
  ], JSON_PRETTY_PRINT);
"
```

## 12. Disable Live Mode After Testing

Immediately revert local configuration when finished testing:

```dotenv
PLIVO_LIVE_ENABLED=false
```

```bash
docker compose restart worker app
```

## 13. Troubleshoot Errors Safely (Without Exposing Secrets)

- **Ambiguous / Timeout Calls (`initiation_state = ambiguous`)**:
  - `StartPlivoCall` uses `$tries = 1` and short separate DB transactions so network timeouts never hold MySQL locks and never auto-redial Plivo.
  - If Plivo timed out without accepting the call and no webhooks arrived after 5 minutes, clear stuck calls safely without redialing:
    ```bash
    docker compose exec app php artisan calls:recover-ambiguous --minutes=5
    ```
- **HTTP `403` on Webhooks**:
  - Verify `PLIVO_WEBHOOK_BASE_URL` matches the exact HTTPS tunnel domain Plivo requests (no trailing slash mismatch).
  - Verify `PLIVO_AUTH_TOKEN` matches the account/subaccount placing the call.
- **Failed Webhook Jobs (`processed_at IS NULL`)**:
  - Events remain safely stored in `webhook_events`; inspect failed jobs (`php artisan queue:failed`) and retry (`php artisan queue:retry <id>`).
- **Webhook Data Retention & Redaction**:
  - `PlivoWebhookPayloadSanitizer` strips raw `From`, `To`, `DialBLegFrom`, and `DialBLegTo` values before persisting to `webhook_events.payload` (retaining only masked endpoints and correlation UUIDs). Prune processed `webhook_events` periodically per organizational retention policy (e.g., 30–90 days).
