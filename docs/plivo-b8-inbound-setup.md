# MY CONNECT — Plivo Inbound Calling & IVR Routing Guide (B8)

> **Security notice:** Keep `PLIVO_LIVE_ENABLED=false` during local development and automated testing. Never commit real Plivo Auth IDs, Auth Tokens, or real customer/employee telephone numbers.

---

## 1. Inbound Calling Architecture

All customers dial one shared central number (`PLIVO_INBOUND_NUMBER`). Plivo queries your Laravel backend synchronously at each interactive step (`answer` -> `extension`) and reports call progress asynchronously (`dial-result`, `dial-callback`, `hangup`) into `webhook_events` + queued `ProcessPlivoWebhookEvent` jobs.

- Incoming caller A-leg UUID is persisted in `calls.provider_inbound_call_uuid` (unique) and `calls.customer_leg_uuid`.
- Routed employee B-leg UUID is persisted in `calls.employee_leg_uuid` when `<Dial>` connects.
- Both inbound routing and `StartOutboundCall` lock the employee's `users` row (`lockForUpdate()`) before checking `EmployeeCallOccupancy`, preventing simultaneous inbound/outbound double-booking.

## 2. IVR Extension Routing Flow

1. Caller dials `PLIVO_INBOUND_NUMBER`.
2. Plivo requests `/webhooks/plivo/inbound/answer` (`POST` / `GET`).
3. Laravel validates Plivo V3 signature, verifies `To == PLIVO_INBOUND_NUMBER`, normalizes `From`, creates a single `Call` (`direction = inbound`, `branch_id = null`, `employee_id = null`), and responds with Plivo `<GetInput>` + `<Redirect>` XML:
   - Prompt: *"Welcome to MY CONNECT. Please enter your employee extension."*
   - `inputType="dtmf"`, `executionTimeout="10"`, `digitEndTimeout="3"`, `finishOnKey="#"`, `numDigits="6"`.
4. Plivo posts collected `Digits` (or hits `<Redirect>` with `ivr_timeout=1`) to `/webhooks/plivo/inbound/extension`.
5. Invalid/unknown/timed-out input retries up to `PLIVO_INBOUND_IVR_RETRIES` (default `2`) using non-identifying messages so extension enumeration is impossible. Exhausted retries close cleanly and enqueue a callback in the `organization` intake queue.
6. Valid extension locks the matched `User` row, checks eligibility + availability + occupancy, matches CRM customer within authorized scope, and either returns `<Dial>` XML targeting `$employee->registered_phone` or executes missed-call callback routing.

## 3. Exact Webhook URLs and HTTP Methods

All routes are registered in `routes/webhooks.php` (CSRF-free) and enforce Plivo V3 HMAC-SHA256 verification via `VerifyPlivoSignature`:

| Endpoint | HTTP Methods | Processing Mode | Purpose |
|---|---|---|---|
| `/webhooks/plivo/inbound/answer` | `GET`, `POST` | Synchronous XML | Creates inbound `Call`, returns `<GetInput>` IVR prompt |
| `/webhooks/plivo/inbound/extension` | `GET`, `POST` | Synchronous XML | Validates `Digits`, locks & routes employee or creates fallback callback |
| `/webhooks/plivo/inbound/dial-result` | `POST` | Sync XML + Queued Job | Receives `<Dial action>` (`DialStatus`, `DialBLegDuration`), reconciles connected vs missed |
| `/webhooks/plivo/inbound/dial-callback` | `POST` | Queued Job | Receives live `<Dial callbackUrl>` (`DialAction=ring\|answer\|connected\|hangup`) |
| `/webhooks/plivo/inbound/hangup` | `POST` | Queued Job | Handles A-leg hangup (including caller dropping during IVR before entering extension) |

## 4. Plivo Voice Application Setup

1. Open **Plivo Console -> Voice -> Applications -> XML Applications -> Add New Application**.
2. Set:
   - **Application Name**: `MY CONNECT Inbound`
   - **Answer URL**: `https://<YOUR_PUBLIC_HTTPS_HOST>/webhooks/plivo/inbound/answer` (`Method: POST`)
   - **Hangup URL**: `https://<YOUR_PUBLIC_HTTPS_HOST>/webhooks/plivo/inbound/hangup` (`Method: POST`)
3. Save the Application. (Extension routing, dial-result, and dial-callback URLs are generated dynamically in Plivo XML from `PLIVO_WEBHOOK_BASE_URL` or `APP_URL`.)

## 5. Attach the Application to the Authorized Inbound Number

1. In **Plivo Console -> Phone Numbers -> Your Numbers**, select `<PLIVO_INBOUND_NUMBER>`.
2. Under **Voice Application**, assign `MY CONNECT Inbound` and click **Update**.

## 6. HTTPS Configuration Requirements

Set your public HTTPS domain (or local tunnel URL such as Cloudflare Tunnel / ngrok forwarding to port `80`) in untracked `.env`:

```dotenv
PLIVO_INBOUND_NUMBER=<+91XXXXXXXXXX>
PLIVO_OUTBOUND_NUMBER=<+91YYYYYYYYYY>
PLIVO_WEBHOOK_BASE_URL=https://<YOUR_PUBLIC_HTTPS_HOST>
PLIVO_INBOUND_IVR_RETRIES=2
PLIVO_INBOUND_DIAL_TIMEOUT=25
```

`PlivoV3SignatureValidator` computes V3 HMAC signatures against `PLIVO_WEBHOOK_BASE_URL` directly when configured so untrusted `X-Forwarded-*` headers cannot bypass validation.

## 7. Employee Availability and Routing Rules

An employee matched by unique `extension` is dialed **only when all conditions hold** under row lock:
- `is_active === true` and account activated (`password !== null`).
- `branch_id !== null` and valid E.164 `registered_phone`.
- `availability === available`.
- Zero active calls (`reserved`, `connecting`, `answered`) and zero unresolved live telephony states (`claiming`, `ambiguous`, or `dial_started_at != null && b_leg_reconciled_at == null`).

*(Per `AGENTS.md`, an unsaved pending outcome blocks new **outbound** calls (`409 DISPOSITION_REQUIRED`), whereas eligible **inbound** calls still ring the available employee unless they are currently on/reconciling another live call. Once a connected inbound call has `disposition_required = true`, future outbound calls are blocked until saved.)*

When `<Dial>` runs, `callerId` uses `PLIVO_OUTBOUND_NUMBER` (falling back to `PLIVO_INBOUND_NUMBER`) to comply with carrier/Indian TRAI caller ID restrictions rather than spoofing the caller's PSTN CLI.

## 8. Callback Queue Assignment Rules

Inside one database transaction (`CreateMissedCallFollowUp`), protected by `UNIQUE(follow_ups.source_call_id)`:
1. **Employee assigned (`assigned_to = employee.id`, `queue = null`)**: Employee is eligible & `available`, and either was busy on another call or `<Dial>` ended unanswered/busy/failed.
2. **Branch queue (`branch_id = employee.branch_id`, `assigned_to = null`, `queue = branch`)**: Employee was `unavailable`, disabled, or ineligible while their branch is known (visible to same-branch `branch_admin` and `super_admin` only; hidden from employees/team leaders).
3. **Organization intake queue (`branch_id = null`, `assigned_to = null`, `queue = organization`)**: Branch cannot be determined (unknown extension, IVR timeout/retry exhaustion, caller drop during IVR, or user without branch). Restricted strictly to `super_admin`.

## 9. Customer Matching and Privacy Rules

- `MatchInboundCustomer` normalizes E.164 phone numbers (`PhoneNormalizer`) and searches strictly within the routed employee's `branch_id`.
- Attaches `customer_id` (and single assigned `lead_id` if unique) **only** when exactly one branch customer matches AND `CustomerPolicy::view($employee, $customer)` permits access.
- Cross-branch customers, unauthorized same-branch customers, and ambiguous duplicate phone matches keep `customer_id = null` and preserve masked/raw `callback_phone` cleanly without inventing customer rows.
- Zero CRM names, phone numbers, or employee names are returned in Plivo IVR `<Speak>`/`<Dial>` XML or stored unmasked in `webhook_events.payload`.

## 10. Local Fake-Provider Testing

```bash
docker compose exec app php artisan test tests/Feature/Telephony/PlivoInboundIvrAndRoutingTest.php tests/Feature/Telephony/PlivoInboundLifecycleAndCrmTest.php
```

## 11. MySQL Concurrency Test Commands

```bash
# Run B8 inbound concurrency tests on isolated MySQL 8 myconnect_test
docker compose exec app ./vendor/bin/pest -c phpunit.mysql.xml tests/MySql/B8InboundConcurrencyTest.php

# Run complete SQLite + MySQL 8 regression suites
docker compose exec app php artisan test
docker compose exec app ./vendor/bin/pest -c phpunit.mysql.xml
```

## 12. Manual Live Inbound Acceptance Steps (Run Only When Authorized)

1. Configure `PLIVO_AUTH_ID`, `PLIVO_AUTH_TOKEN`, `PLIVO_INBOUND_NUMBER`, `PLIVO_OUTBOUND_NUMBER`, `PLIVO_WEBHOOK_BASE_URL`, `PLIVO_LIVE_ENABLED=true`, and ensure the Plivo Inbound Voice Application points to `/webhooks/plivo/inbound/answer`.
2. Restart `worker` and `app`, set a seeded test employee to `available` (`PATCH /api/v1/me/availability`).
3. Dial `<PLIVO_INBOUND_NUMBER>` from a test customer phone; hear IVR prompt and enter the employee's extension (e.g. `101`).
4. Answer the employee handset, verify two-way audio, and hang up.
5. Verify `GET /api/v1/calls` & `GET /api/v1/me` show the connected `inbound` call (`answered_at`, `ended_at`, `duration_seconds`, `disposition_required: true`) and that `POST /api/v1/calls` is blocked with `409 DISPOSITION_REQUIRED` until `PUT /api/v1/calls/{id}/disposition` is saved.
6. Dial `<PLIVO_INBOUND_NUMBER>` again, enter `101`, and let the employee handset ring out unanswered.
7. Verify `GET /api/v1/follow-ups` contains **exactly one** `missed_call` follow-up and that replaying the signed `dial-result` webhook creates no duplicates.
8. Revert `PLIVO_LIVE_ENABLED=false`.

## 13. Webhook Recovery and Troubleshooting

- **Premature hangup / delayed answer race**: If `dial-result(no-answer)` arrives before delayed `dial-callback(answer)`, `ProcessPlivoCallWebhook` promotes the call to `Ended`, enforces `disposition_required = true`, and removes any un-worked premature `MissedCall` follow-up so connected calls never keep inconsistent missed callbacks.
- **Unprocessed events**: Re-queue any orphaned `webhook_events` rows (`processed_at IS NULL`) with:
  ```bash
  docker compose exec app php artisan webhooks:recover-unprocessed
  ```

## 14. Remaining Provider Uncertainties

- **Repeated `<GetInput>` / `<Dial>` XML responses on Plivo retries**: Because live Plivo acceptance has not yet been executed against carrier networks, Plivo retry behavior on slow `<GetInput>`/`<Dial>` HTTP XML responses (specifically edge timing between `executionTimeout`, `#` key terminators, and fallback retries) should be verified during initial live inbound acceptance while `PLIVO_LIVE_ENABLED=true`.
- **Indian carrier CLI display**: `<Dial callerId>` uses the organization Plivo DID rather than the external PSTN caller's CLI; live acceptance should confirm carrier acceptance on Indian handsets.
