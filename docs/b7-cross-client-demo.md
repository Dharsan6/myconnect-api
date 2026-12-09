# MY CONNECT — B7 Cross-Client Blocking Proof & Demonstration Guide

> **Safety reminder:** Keep `PLIVO_LIVE_ENABLED=false` during all B7 local demonstrations. The internal web demonstration route (`POST /internal/web/calls`) is restricted strictly to `local` and `testing` environments when `MYCONNECT_WEB_DEMO_ENABLED=true`.

---

## 1. Why the Backend Enforces Mandatory Dispositions

If pending dispositions were checked only inside the Flutter app UI, an employee could close the app, log in from another device, or switch to a web dashboard and bypass the previous call's outcome.

MY CONNECT prevents this server-side by putting **every outbound call entry point** through one authoritative service: `App\Services\StartOutboundCall`.

- **Mobile API**: `POST /api/v1/calls` (`CallController@store`) -> `StartOutboundCall`
- **Web Entry Point**: `WebOutboundCallEntryPoint` (exposed in local/testing demos via `POST /internal/web/calls`) -> `StartOutboundCall`

Inside one MySQL `DB::transaction`, `StartOutboundCall` locks the employee's `users` row (`lockForUpdate()`) and checks:
1. `(employee_id, client_request_id)` idempotent retry -> HTTP `200` with original call.
2. Pending required outcome (`disposition_required = true AND disposition_saved_at IS NULL`) -> HTTP `409 DISPOSITION_REQUIRED` (`details.pending_call_id`).
3. Active call (`reserved`, `connecting`, `answered`) or unresolved telephony state (`initiation_state in [claiming, ambiguous]` or `dial_started_at IS NOT NULL AND b_leg_reconciled_at IS NULL`) -> HTTP `409 EMPLOYEE_BUSY`.

---

## 2. Import the Postman Collection

1. Import [docs/postman/MY-CONNECT-B7.postman_collection.json](postman/MY-CONNECT-B7.postman_collection.json) into Postman.
2. Import [docs/postman/MY-CONNECT-B7.postman_environment.json](postman/MY-CONNECT-B7.postman_environment.json) and select it as your active environment.

---

## 3. Prepare Isolated Synthetic Demonstration Data

Ensure `MYCONNECT_WEB_DEMO_ENABLED=true` and `PLIVO_LIVE_ENABLED=false` in your local `.env`, then restart PHP-FPM / check config cache (`php artisan config:clear`):

```bash
docker compose exec app php artisan demo:b7-pending-call
```

This creates an isolated synthetic employee (`DEMO-B7-799`), synthetic customer, synthetic lead, and a **simulated** `ended` call (`[SIMULATED B7 DEMO CALL - NO PLIVO CALL PLACED]`) with `disposition_required = true`, printing:
- `DEMO_LEAD_ID`
- `DEMO_PENDING_CALL_ID`
- `DEMO_ACCESS_TOKEN`

Copy those three values into your Postman environment (`lead_id`, `pending_call_id`, `access_token`). No existing `DemoSeeder` accounts or dev leads are modified, and **zero Plivo calls are placed**.

---

## 4. Walkthrough: Cross-Client Blocking & Unlocking

1. **Both Clients Blocked (Requests 03–07)**:
   - Run **03 - Employee profile** (`GET /api/v1/me`) and confirm `pending_call_id` matches.
   - Run **06 - Mobile call reservation** (`POST /api/v1/calls`) -> returns **HTTP 409** `DISPOSITION_REQUIRED` with `details.pending_call_id`.
   - Run **07 - Internal web call reservation** (`POST /internal/web/calls`) -> returns the exact same **HTTP 409** `DISPOSITION_REQUIRED` and `details.pending_call_id`.
2. **Submit Disposition & Unlock (Request 08)**:
   - Run **08 - Mobile disposition submission** (`PUT /api/v1/calls/{{pending_call_id}}/disposition`) -> atomically saves `disposition`, records an `Interaction`, and clears the pending-outcome block.
   - Run **09 - Web reservation after disposition** (`POST /internal/web/calls`) -> succeeds with **HTTP 201** `status: "reserved"`.
3. **Lost-Response Idempotency Across Clients (Request 10)**:
   - **09** generates and saves a UUID in `client_request_id` and records `last_call_id`.
   - Run **10 - Idempotent retry across clients** (`POST /api/v1/calls` reusing `{{client_request_id}}`) -> returns **HTTP 200** with the exact same `id` (`last_call_id`) without creating a second call or queueing another Plivo job.

---

## 5. Run Automated Concurrency & Safety Tests

```bash
# Full SQLite suite (includes B7 cross-client & telephony safeguard tests)
docker compose exec app php artisan test

# Full MySQL 8 suite (includes 50-request B5 test, B6 worker/webhook tests, and 24-process B7 mobile+web race)
docker compose exec app ./vendor/bin/pest -c phpunit.mysql.xml
```

---

## 6. Clean Up Demonstration Data & Disable Internal Route

Remove only the B7 synthetic demonstration records:

```bash
docker compose exec app php artisan demo:b7-pending-call --cleanup
```

Set `MYCONNECT_WEB_DEMO_ENABLED=false` in `.env` and clear cached config (`docker compose exec app php artisan config:clear`) when finished. Note that `EnsureWebDemoEnabled` also blocks `/internal/web/calls` (`404 NOT_FOUND`) whenever `APP_ENV` is not `local` or `testing`.

---

## 7. Member A Integration Summary

- Mobile app relies on `GET /api/v1/me` (`pending_call_id`) and `GET /api/v1/me/today` (`pending_outcome`) on launch and resume.
- If `POST /api/v1/calls` returns `409 DISPOSITION_REQUIRED`, open the disposition screen for `error.details.pending_call_id` and submit `PUT /api/v1/calls/{id}/disposition`.
- If `POST /api/v1/calls` returns `409 EMPLOYEE_BUSY`, show the active/reconciling call state; on network timeout, always retry with the exact same UUID `client_request_id` (`200` returns the existing call safely).
