# MY CONNECT — Backend API (`myconnect-api`)

Laravel backend for the **MY CONNECT** telecaller mobile and web workspace.

> **Important:** API endpoints, schemas, error envelopes, and enums must match `contract/openapi.yaml` and `contract/CONVENTIONS.md`. Never commit `.env`, credentials, or real secrets.

---

## Prerequisites

- [Docker](https://docs.docker.com/get-docker/) and Docker Compose v2 (`docker compose`)
- Git

---

## Services (`docker-compose.yml`)

| Service | Container | Purpose |
|---|---|---|
| `app` | `myconnect-app` | PHP-FPM 8.3 application runtime |
| `nginx` | `myconnect-nginx` | Web server exposing the Laravel app (`http://localhost` by default) |
| `mysql` | `myconnect-mysql` | MySQL 8.0 (`utf8mb4`, persistent named volume `mysql_data`) |
| `redis` | `myconnect-redis` | Redis 7 cache and queue backend (`redis_data`) |
| `worker` | `myconnect-worker` | Queue worker running `php artisan queue:work redis --tries=3` |
| `reverb` | `myconnect-reverb` | WebSocket server running `php artisan reverb:start --host=0.0.0.0 --port=8080` |

---

## Setup & Environment Configuration

1. Copy the environment template:

   ```bash
   cp .env.example .env
   ```

2. Review `.env` and fill in environment-specific values when needed:
   - **App & Database**: `APP_URL`, `APP_PORT` (default `80`), `DB_*` (`DB_HOST=mysql`)
   - **Redis / Cache / Queue**: `REDIS_*` (`REDIS_HOST=redis`), `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`
   - **Realtime (Reverb)**: `BROADCAST_CONNECTION=reverb`, `REVERB_*`
   - **Telephony (Plivo)**: `PLIVO_AUTH_ID`, `PLIVO_AUTH_TOKEN`, `PLIVO_INBOUND_NUMBER`, `PLIVO_OUTBOUND_NUMBER`
   - **Push (Firebase)**: `FIREBASE_CREDENTIALS` (path to service-account JSON, never committed)
   - **Recordings (Private S3)**: `AWS_*` (including private `AWS_BUCKET`) and `RECORDINGS_DISK=s3`
   - **Demo Test Phones**: `DEMO_SUPER_ADMIN_PHONE`, `DEMO_BRANCH_ADMIN_1_PHONE`, `DEMO_TEAM_LEADER_1_PHONE`, `DEMO_EMPLOYEE_101_PHONE`, `DEMO_EMPLOYEE_102_PHONE`, `DEMO_BRANCH_ADMIN_2_PHONE`, `DEMO_TEAM_LEADER_2_PHONE`, `DEMO_EMPLOYEE_201_PHONE`, `DEMO_EMPLOYEE_202_PHONE` (synthetic E.164 placeholders in `.env.example`; override in `.env` with designated test numbers when testing live telephony)

3. Build and start all services:

   ```bash
   docker compose up -d --build
   ```

4. Install PHP dependencies and generate the application key (first-time setup):

   ```bash
   docker compose exec app composer install
   docker compose exec app php artisan key:generate
   ```

5. Run database migrations (and seeders when available):

   ```bash
   docker compose exec app php artisan migrate --seed
   ```

---

## Common Commands (`AGENTS.md` Section 9)

Start all services in the background:

```bash
docker compose up -d
```

Stop all services:

```bash
docker compose down
```

Install Composer dependencies:

```bash
docker compose exec app composer install
```

Run migrations and seeders:

```bash
docker compose exec app php artisan migrate --seed
```

Run the queue worker manually (also managed by the `worker` service):

```bash
docker compose exec app php artisan queue:work redis --tries=3
```

Start Reverb manually (also managed by the `reverb` service):

```bash
docker compose exec app php artisan reverb:start
```

---

## Database Structure & Migrations

The relational schema is multi-branch isolated (`branch_id` on tenant-owned tables) on MySQL 8 (`InnoDB`, `utf8mb4`):

- **Organization & Auth**: `branches`, `teams`, `users` (roles, unique `extension`, E.164 `registered_phone`, `availability`), `activation_codes` (hashed one-time codes), `device_tokens` (unique `fcm_token`)
- **CRM**: `customers` (branch-scoped, JSON `tags`), `leads` (assigned telecaller, `LeadStatus`, follow-up schedule)
- **Calling & Tasks**: `calls` (unique `(employee_id, client_request_id)`, separate technical `status` and business `disposition`, `disposition_required`), `follow_ups` (unique `source_call_id` for missed-call dedup, `queue`, `reason`, `status`), `interactions`, `recordings` (private S3 `storage_key`), `webhook_events` (unique `unique_key` for idempotency)

Migration and seeding commands:

```bash
# Run pending migrations
docker compose exec app php artisan migrate

# Roll back the last batch of migrations
docker compose exec app php artisan migrate:rollback

# Fresh migration and demo seed (local/disposable DB only; prints demo activation codes)
docker compose exec app php artisan migrate:fresh --seed

# Run DemoSeeder directly
docker compose exec app php artisan db:seed --class=DemoSeeder
```

### Demo Account Structure (`DemoSeeder`)

Running `DemoSeeder` in `local` environment creates synthetic CRM data and prints one-time activation codes (stored hashed in `activation_codes`) to the console:

- **1 Super Admin** (`SA001`, org-wide)
- **2 Branches** (`BLR` — Bengaluru South, `MUM` — Mumbai West), each with:
  - **1 Team**
  - **1 Branch Admin**
  - **1 Team Leader**
  - **2 Employees** with unique extensions (`101`, `102` in `BLR`; `201`, `202` in `MUM`) and `registered_phone` loaded from `DEMO_EMPLOYEE_*_PHONE`
  - **20 synthetic Indian customers** and **20 synthetic leads** across all `LeadStatus` values

---

## Authentication & Account Endpoints (B2)

All API endpoints are served under `/api/v1` and return JSON using the shared contract envelope (`contract/CONVENTIONS.md`, `contract/openapi.yaml`).

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `POST` | `/api/v1/auth/activate` | Public (`5/min` per IP + identifier) | Activate account with one-time code, set password, issue token |
| `POST` | `/api/v1/auth/login` | Public (`5/min` per IP + identifier) | Sign in with email or `employee_code` and issue token |
| `POST` | `/api/v1/auth/logout` | `Bearer` (`auth:sanctum`) | Revoke current token (and optionally remove `fcm_token`) |
| `GET` | `/api/v1/me` | `Bearer` (`auth:sanctum`) | Fetch current employee `Profile` (`availability`, `pending_call_id`) |
| `PATCH` | `/api/v1/me/availability` | `Bearer` (`auth:sanctum`) | Set `available` or `unavailable` (`on_a_call` is server-computed) |
| `POST` | `/api/v1/me/devices` | `Bearer` (`auth:sanctum`) | Register or upsert FCM token (`android` \| `ios`) |
| `DELETE` | `/api/v1/me/devices?fcm_token=...` | `Bearer` (`auth:sanctum`) | Remove current user's FCM token |

### Example `curl` Flow (Placeholders Only)

1. **Activate a seeded employee** (use the code printed locally by `DemoSeeder`):

   ```bash
   curl -s -X POST http://localhost/api/v1/auth/activate \
     -H "Content-Type: application/json" \
     -d '{
       "employee_identifier": "<EMAIL_OR_EMPLOYEE_CODE>",
       "activation_code": "<ONE_TIME_CODE>",
       "password": "<NEW_PASSWORD_MIN_8_CHARS>",
       "device_name": "Pixel 8"
     }'
   ```

2. **Log in**:

   ```bash
   curl -s -X POST http://localhost/api/v1/auth/login \
     -H "Content-Type: application/json" \
     -d '{
       "employee_identifier": "<EMAIL_OR_EMPLOYEE_CODE>",
       "password": "<PASSWORD>",
       "device_name": "Pixel 8"
     }'
   ```

3. **Retrieve profile** using the returned Sanctum token:

   ```bash
   curl -s http://localhost/api/v1/me \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

4. **Change availability** (`available` or `unavailable`):

   ```bash
   curl -s -X PATCH http://localhost/api/v1/me/availability \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"availability":"available"}'
   ```

5. **Register and remove an FCM device token**:

   ```bash
   curl -s -X POST http://localhost/api/v1/me/devices \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"fcm_token":"<FCM_TOKEN>","platform":"android"}'

   curl -s -X DELETE "http://localhost/api/v1/me/devices?fcm_token=<FCM_TOKEN>" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

6. **Log out** (revokes only the current token, optionally removes `fcm_token`):

   ```bash
   curl -s -X POST http://localhost/api/v1/auth/logout \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"fcm_token":"<FCM_TOKEN>"}'
   ```

### Mobile Integration Guide (Member A)

- **Auth session (`POST /auth/activate`, `POST /auth/login`)**: returns `200` with `{"token":"<bearer-token>","profile":{...}}`. Store `token` securely and send `Authorization: Bearer <token>` on all protected routes.
- **Profile shape (`GET /me`, `PATCH /me/availability`)**:
  ```json
  {
    "id": "4",
    "name": "Employee Name",
    "role": "employee",
    "branch": { "id": "1", "name": "Bengaluru South" },
    "team": { "id": "1", "name": "Bengaluru Alpha Team" },
    "extension": "101",
    "registered_phone": "+919000000101",
    "availability": "unavailable",
    "pending_call_id": null
  }
  ```
- **Availability**: send only `"available"` or `"unavailable"`. `"on_a_call"` is computed by the server while an active call exists and is rejected with `422 VALIDATION_FAILED` if sent by the client.
- **Errors**: non-2xx responses use `{"error":{"code":"...","message":"...","details":{...}}}` (`UNAUTHENTICATED`, `VALIDATION_FAILED` with `details.fields`, `RATE_LIMITED`, `FORBIDDEN`, `NOT_FOUND`, `SERVER_ERROR`).

---

## CRM Read Endpoints & Branch Isolation (B3)

All CRM routes require `Authorization: Bearer <token>` (`auth:sanctum`) and are protected by both `BelongsToBranch` (`BranchScope`) and Laravel Policies.

| Method | Path | Query Params | Purpose |
|---|---|---|---|
| `GET` | `/api/v1/leads` | `q`, `status`, `limit` (1–50, default 20), `cursor` | Authorized leads sorted by `next_action_at` asc (nulls last), then `id` asc |
| `GET` | `/api/v1/leads/{id}` | — | Lead detail with embedded `customer` |
| `GET` | `/api/v1/customers/{id}` | — | Customer profile (when authorized) |
| `GET` | `/api/v1/customers/{id}/interactions` | `limit` (1–50, default 20), `cursor` | Customer timeline ordered newest first (`occurred_at` desc, `id` desc) |

### Role, Branch & Phone Masking Rules

- **`super_admin`**: accesses permitted records across all branches; receives full E.164 `phone` on `Customer`.
- **`branch_admin`**: accesses all records in their own branch; receives full E.164 `phone` on `Customer`.
- **`team_leader`**: accesses records owned by themselves or members of their own team in their branch; receives full E.164 `phone` on authorized `Customer` records.
- **`employee`**: accesses only their own assigned leads, own calls, own follow-ups, and derived customers/interactions in their branch. List phone numbers are masked (e.g. `+91 98••• ••210`), and unmasked `phone` is omitted on `Customer` / `LeadDetail` for employees.
- **Recordings & Provider IDs**: never returned on employee CRM endpoints (`RecordingPolicy` restricts recording access to `super_admin` and same-branch `branch_admin`).
- **Trusted system context**: seeders, Artisan commands, and future queued jobs/verified webhooks bypass `BranchScope` only outside HTTP user routes or explicitly via `App\Models\Scopes\BranchScope::withoutBranchScope(...)`. Unauthenticated HTTP requests fail closed.

### CRM Examples (Synthetic Data)

1. **Search, filter, and paginate leads**:

   ```bash
   curl -s "http://localhost/api/v1/leads?q=Aarav&status=interested&limit=20" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

   Response (`200 OK`):

   ```json
   {
     "data": [
       {
         "id": "12",
         "customer_id": "12",
         "customer_name": "Aarav Sharma",
         "phone_masked": "+91 98••• ••210",
         "status": "interested",
         "next_action": "Follow up on demo feedback",
         "next_action_at": "2026-12-10T09:00:00Z",
         "last_contacted_at": null
       }
     ],
     "next_cursor": null
   }
   ```

   Pass `next_cursor` back as `?cursor=<opaque>` to fetch the next page.

2. **Lead detail & Customer detail**:

   ```bash
   curl -s http://localhost/api/v1/leads/12 -H "Authorization: Bearer <SANCTUM_TOKEN>"
   curl -s http://localhost/api/v1/customers/12 -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

   `Customer` shape (note `phone` is omitted for `employee` role):

   ```json
   {
     "id": "12",
     "name": "Aarav Sharma",
     "email": "aarav.sharma@example.in",
     "city": "Bengaluru",
     "tags": ["inbound-web"]
   }
   ```

3. **Customer interaction history**:

   ```bash
   curl -s "http://localhost/api/v1/customers/12/interactions?limit=20" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

4. **Expected error responses**:
   - `401 UNAUTHENTICATED`: missing/invalid bearer token
   - `403 FORBIDDEN`: same-branch record belonging to another employee/team
   - `404 NOT_FOUND`: non-existent ID, invalid ID format, or cross-branch record
   - `422 VALIDATION_FAILED`: invalid `status`, `limit` out of `1..50`, or malformed `cursor`

### Mobile Handoff Summary (Member A)

- All four CRM endpoints are live under `/api/v1` and validated against `contract/openapi.yaml`.
- Display `phone_masked` verbatim (`+91 98••• ••210`); do not expect `customer.phone` when signed in as an `employee`.
- Treat both `403` and `404` as "record not available" per `contract/CONVENTIONS.md`.
- Send `next_cursor` opaque string verbatim in `?cursor=` when non-null.

---

## Today's Work, Follow-ups & Employee Activity (B4)

All B4 routes require `Authorization: Bearer <token>` (`auth:sanctum`).

| Method | Path | Query Params | Purpose |
|---|---|---|---|
| `GET` | `/api/v1/me/today` | — | Employee workspace: `pending_outcome`, `assigned_leads`, `callbacks_due_today`, `overdue_follow_ups` |
| `GET` | `/api/v1/follow-ups` | `status`, `limit` (1–50, default 20), `cursor` | Cursor-paginated follow-ups sorted by `due_at` asc, then `id` asc |
| `PATCH` | `/api/v1/follow-ups/{id}` | — | `complete` or `reschedule` (with future `due_at`) in one DB transaction |
| `GET` | `/api/v1/me/activity` | `range` (`today` \| `week` \| `month`, default `week`) | Employee activity counts and recent calls |

### Server-Side Overdue & Activity Metric Definitions

- **Overdue computation**: Computed dynamically on read (`due_at < now('UTC')` and `status != completed`). `GET /api/v1/follow-ups?status=overdue` filters using the same server-side rule.
- **Business timezone**: Daily/weekly/monthly boundaries use the employee's branch timezone (default `Asia/Kolkata`) converted to UTC for queries.
- **Activity Metrics (`App\Services\ActivityMetrics`)**:
  - `outbound_calls`: Outbound calls (`direction = outbound`) belonging to the employee within the reporting window (`COALESCE(started_at, created_at)`).
  - `answered_calls`: Calls where the **customer leg** answered (`answered_at` non-null within the window; employee-leg-only answers are excluded).
  - `completed_follow_ups`: Follow-ups assigned to the employee with `status = completed` and `completed_at` within the window (repeated completion taps do not double-count).
  - `conversions`: Calls with `disposition = converted` and `disposition_saved_at` within the window.

### Example `curl` Commands (Placeholders Only)

1. **Today's workspace**:

   ```bash
   curl -s http://localhost/api/v1/me/today \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

2. **List & paginate follow-ups**:

   ```bash
   curl -s "http://localhost/api/v1/follow-ups?status=overdue&limit=20" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"

   curl -s "http://localhost/api/v1/follow-ups?limit=20&cursor=<NEXT_CURSOR>" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

3. **Complete or reschedule a follow-up**:

   ```bash
   curl -s -X PATCH http://localhost/api/v1/follow-ups/10 \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"action":"complete","notes":"Spoke with customer"}'

   curl -s -X PATCH http://localhost/api/v1/follow-ups/10 \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"action":"reschedule","due_at":"2026-12-10T09:00:00Z","notes":"Call tomorrow morning"}'
   ```

4. **Employee activity metrics**:

   ```bash
   curl -s "http://localhost/api/v1/me/activity?range=today" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

5. **Expected responses**:
   - `200 OK`: Exact `Today`, `{ data, next_cursor }`, `FollowUp`, or `Activity` shapes per `contract/openapi.yaml`
   - `401 UNAUTHENTICATED`, `403 FORBIDDEN`, `404 NOT_FOUND`, `422 VALIDATION_FAILED` (invalid `range`/`status`/`action`, missing or past `due_at`, rescheduling a completed follow-up)

### Mobile Handoff Summary (Member A — B4)

- `/me/today`, `/follow-ups`, `/follow-ups/{id}`, and `/me/activity` are ready for `API_MODE=live`.
- Rely on server-returned `status = "overdue"` rather than computing overdue on the device clock.
- Repeated `complete` requests are safe and idempotent; rescheduling a completed follow-up returns `422 VALIDATION_FAILED`.

---

## Calls, Reservation & Mandatory Disposition (B5)

All Calls endpoints require `Authorization: Bearer <token>` (`auth:sanctum`) and are backed by a single authoritative reservation service (`App\Services\StartOutboundCall`) shared across mobile and web entry points.

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/api/v1/calls` | Atomically reserve an outbound call (`201` new, `200` idempotent retry, `409` conflict) |
| `GET` | `/api/v1/calls` | Cursor-paginated call history (`?disposition=pending` for pending outcomes) |
| `GET` | `/api/v1/calls/{id}` | Single call detail (policy-checked, masked phone, no recording or provider IDs) |
| `PUT` | `/api/v1/calls/{id}/disposition` | Atomically save outcome, interaction, lead update, and optional callback follow-up |

### Key Behavior & B5 Stub Mode

- **Targets (`POST /api/v1/calls`)**: send `client_request_id` (UUID) plus **exactly one** of `lead_id`, `follow_up_id`, or E.164 `phone`.
- **Idempotency**: reuse the same `client_request_id` on retries for the same tap; a repeated `(employee_id, client_request_id)` returns the existing call (`HTTP 200`) without creating duplicates or re-queuing `StartPlivoCall`.
- **HTTP 409 Conflicts**:
  - `DISPOSITION_REQUIRED`: returns `error.details.pending_call_id` when a prior call has `disposition_required = true` and `disposition_saved_at IS NULL`. Blocks both mobile and web callers until `PUT /calls/{id}/disposition` is saved.
  - `EMPLOYEE_BUSY`: returned when the employee has an active call (`reserved`, `connecting`, or `answered`).
- **Mandatory Disposition (`PUT /api/v1/calls/{id}/disposition`)**:
  - Allowed values: `interested`, `not_interested`, `converted`, `wrong_number`, `callback_requested`.
  - `callback_at` (future UTC ISO-8601) is **required** when `disposition = callback_requested` and **prohibited** otherwise.
  - Persists disposition, `Interaction` (supports customerless calls via nullable `interactions.customer_id`), `FollowUp` (when `callback_requested`), and `Lead` status update in one transaction.
- **B5 Telephony Stub (`NullPlivoClient`)**: live Plivo Voice API calls are disabled until B6. `StartOutboundCall` dispatches `StartPlivoCall` after commit; in B5 local dev, `NullPlivoClient` performs no external HTTP calls and leaves `status = reserved` without falsely marking calls answered.

### Example `curl` Commands (Synthetic Data)

1. **Reserve a call (from a lead or direct E.164 phone)**:

   ```bash
   curl -s -X POST http://localhost/api/v1/calls \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"lead_id":"1","client_request_id":"11111111-1111-4111-8111-111111111111"}'
   ```

2. **Find calls awaiting disposition & fetch call detail**:

   ```bash
   curl -s "http://localhost/api/v1/calls?disposition=pending" \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"

   curl -s http://localhost/api/v1/calls/1 \
     -H "Authorization: Bearer <SANCTUM_TOKEN>"
   ```

3. **Save disposition (with optional callback)**:

   ```bash
   curl -s -X PUT http://localhost/api/v1/calls/1/disposition \
     -H "Authorization: Bearer <SANCTUM_TOKEN>" \
     -H "Content-Type: application/json" \
     -d '{"disposition":"callback_requested","notes":"Call back tomorrow","callback_at":"2026-12-10T09:00:00Z"}'
   ```

### Spectator Validation Note

- `hotmeteor/spectator` v3.0.4 has a known limitation translating OpenAPI 3.0 `{ allOf: [ { $ref: ... } ], nullable: true }` schemas (`Call.disposition` and `Today.pending_outcome`). Request schemas (`assertValidRequest()`) and error responses (`403`, `409`, `422`) validate directly via Spectator, while `200`/`201` `Call` and `Today` response payloads are additionally verified with explicit field/type/enum assertions in Pest without modifying `contract/openapi.yaml`.

### Mobile Handoff Summary (Member A — B5)

- Generate one UUID `client_request_id` per Call tap and reuse it on retries (`200` means existing call returned; `201` means newly reserved).
- On `409 DISPOSITION_REQUIRED`, navigate to the outcome form for `error.details.pending_call_id`; on `409 EMPLOYEE_BUSY`, show active-call message.
- On `PUT /calls/{id}/disposition`, send `callback_at` (future UTC ISO-8601) only when `disposition == "callback_requested"`.

---

## Plivo Outbound Calling & Secure Webhooks (B6)

B6 adds live Plivo Voice REST API initiation (`LivePlivoClient`, disabled by default via `PLIVO_LIVE_ENABLED=false`) and V3-signed webhook handlers without holding database row locks during external HTTP I/O.

- **Webhook Routes (Plivo V3 HMAC-SHA256 authenticated)**:
  - `GET|POST /webhooks/plivo/outbound/answer` (synchronous Plivo `<Dial><Number>` XML)
  - `POST /webhooks/plivo/outbound/ring` (queued)
  - `POST /webhooks/plivo/outbound/hangup` (queued)
  - `POST /webhooks/plivo/outbound/dial-callback` (queued)
  - `POST /webhooks/plivo/outbound/dial-action` (sync `<Response/>` XML + queued reconciliation)
- **Setup & Live Testing Guide**: See [docs/plivo-b6-setup.md](docs/plivo-b6-setup.md) for the complete 13-step manual Plivo configuration, public HTTPS tunneling, controlled recovery (`php artisan calls:recover-ambiguous`), PII redaction, and retention guide.

---

## Cross-Client Blocking Proof & Telephony Safeguards (B7)

- **Shared Authoritative Path**: Both `POST /api/v1/calls` and the local/testing-only `POST /internal/web/calls` (via `WebOutboundCallEntryPoint`, enabled only when `APP_ENV=local|testing` and `MYCONNECT_WEB_DEMO_ENABLED=true`) delegate to `App\Services\StartOutboundCall`.
- **Postman & Walkthrough Guide**: See [docs/b7-cross-client-demo.md](docs/b7-cross-client-demo.md), [MY-CONNECT-B7.postman_collection.json](docs/postman/MY-CONNECT-B7.postman_collection.json), and [MY-CONNECT-B7.postman_environment.json](docs/postman/MY-CONNECT-B7.postman_environment.json).
- **Synthetic Demo Setup & Cleanup**: `php artisan demo:b7-pending-call` / `php artisan demo:b7-pending-call --cleanup` (never touches seeded demo accounts or invokes Plivo).

---

## Inbound IVR, Employee Routing & Missed-Call Callbacks (B8)

- **Webhook Routes (Plivo V3 HMAC-SHA256 authenticated)**:
  - `GET|POST /webhooks/plivo/inbound/answer` (IVR `<GetInput>` prompt + `<Redirect>` timeout fallback)
  - `GET|POST /webhooks/plivo/inbound/extension` (employee lock/eligibility check, `<Dial>` routing, or queue fallback)
  - `POST /webhooks/plivo/inbound/dial-result` (`<Dial action>` -> connected outcome vs single `missed_call` follow-up)
  - `POST /webhooks/plivo/inbound/dial-callback` (`<Dial callbackUrl>` live events + delayed-answer reconciliation)
  - `POST /webhooks/plivo/inbound/hangup` (caller drop during IVR -> queue fallback)
- **Setup & Operations Guide**: See [docs/plivo-b8-inbound-setup.md](docs/plivo-b8-inbound-setup.md) for IVR configuration, queue visibility rules, customer matching, and live acceptance steps.

### Mobile Handoff Summary (Member A — B8)

- **Inbound call state**: Inbound calls appear in `GET /api/v1/calls`, `GET /api/v1/me` (`pending_call_id`), and `GET /api/v1/me/today` (`pending_outcome`) with `direction: "inbound"`. `answered` / `answered_at` reflects when the **employee answered** the incoming call (never mere IVR pickup), and completed connected inbound calls block new outbound calls (`409 DISPOSITION_REQUIRED`) until `PUT /api/v1/calls/{id}/disposition` is saved.
- **Missed-call follow-ups**: Unanswered/busy inbound calls create at most one `FollowUp` (`reason: "missed_call"`, `status: "scheduled"`) in `GET /api/v1/follow-ups` (`callback_phone_masked` shown when unmatched). Unassigned branch/organization queue items remain hidden from telecallers.
- **Future notifications (B9/B10)**: Domain events `InboundCallReceived`, `MissedCallCreated`, `CallUpdated`, `CallDispositionRequired`, and `FollowUpChanged` fire cleanly post-commit, ready for FCM push and Reverb wiring in B9–B10.

---

## Health Endpoint

Verify the application is reachable through Nginx:

```bash
curl -s http://localhost/api/v1/health
```

Expected response (`200 OK`):

```json
{"status":"ok"}
```

---

## Running Tests & Contract Validation

Run the full Pest test suite (including authentication, security, and Spectator contract tests):

```bash
docker compose exec app php artisan test
```

Run only authentication and account tests:

```bash
docker compose exec app php artisan test tests/Feature/Auth tests/Feature/Account tests/Feature/ApiErrorEnvelopeTest.php
```

Run the full suite including MySQL 8 concurrency tests (50 simultaneous `POST /calls`, concurrent retries, concurrent dispositions, and race tests) against the isolated `myconnect_test` database:

```bash
docker compose exec app ./vendor/bin/pest -c phpunit.mysql.xml
```

Validate the shared OpenAPI contract (`contract/openapi.yaml`) with Spectator:

```bash
docker compose exec app php artisan spectator:validate --spec=openapi.yaml
```

---

## Automated Integration Setup & Preflight Scripts

Use the unified guided assistant under `scripts/` to validate local prerequisites, run the automated B7 Postman proof, harden and launch ngrok tunnels, configure Plivo Voice Applications, and prepare Firebase/AWS credentials for B9–B11:

```bash
./scripts/setup-integrations.sh --all-safe
./scripts/setup-integrations.sh --interactive
```

See [docs/integrations-setup.md](docs/integrations-setup.md) for full details and safety rules (`PLIVO_LIVE_ENABLED=false` default, internal route guards, zero premature billing).

---

## Firebase Push Notifications & Scheduled Reminders (B9)

- **Package & Provider**: `kreait/laravel-firebase` (`kreait/firebase-php` FCM HTTP v1 API via OAuth 2.0 service account JSON; disabled locally by default with `FIREBASE_LIVE_ENABLED=false`).
- **Payload Contract**: High-priority Android **data-only** messages containing strictly `{ "type": "<lead_assigned|follow_up_due|missed_call|pending_outcome|inbound_call>", "id": "<record_id>" }` — zero personal information.
- **Scheduler**: `notifications:send-reminders` runs every minute (`follow_up_due` once within 5 min before `due_at`; `pending_outcome` hourly after 15 min, max 3 times per call).
- **Setup & Testing**:
  ```bash
  ./scripts/setup-firebase.sh --check
  ./scripts/setup-firebase.sh --preflight
  ./scripts/setup-firebase.sh --demo-fake
  ```
  See [docs/firebase-b9-setup.md](docs/firebase-b9-setup.md) for Firebase installation, live acceptance steps, scheduler cron notes, and Member A Android integration.

---

## Laravel Reverb & Real-Time WebSockets (B10)

- **Channel & Auth**: Private per-employee channel `private-employee.{id}` authorized via `POST /broadcasting/auth` (`auth:sanctum`) enforcing strict own-ID matching across all roles.
- **Five Broadcast Events** (queued post-commit on Redis, identifier-only `{"id": "<id>"}` payloads): `call.updated`, `call.disposition_required`, `follow_up.changed`, `lead.assigned`, `inbound.alert`.
- **Verification & Real WebSocket Demo**:
  ```bash
  ./scripts/setup-reverb.sh --check
  ./scripts/setup-reverb.sh --preflight
  ./scripts/setup-reverb.sh --demo
  ```
  See [docs/reverb-b10-setup.md](docs/reverb-b10-setup.md) and [docker/nginx/production-wss.conf.example](docker/nginx/production-wss.conf.example) for Android mobile integration, reconnection sync, and production WSS proxy settings.

---

## Secure Call Recordings & Private AWS S3 Storage (B11)

- **Consent-Gated Recording**: Disabled by default (`PLIVO_RECORDING_ENABLED=false`, `PLIVO_RECORDING_CONSENT_CONFIRMED=false`). Emits Plivo `<Record>` XML only when both flags are `true`.
- **Private Storage Key Layout**: `recordings/{branch_id}/{call_id}.{ext}` (or `recordings/unassigned/{call_id}.{ext}` for unmatched inbound calls) on private S3 (`visibility => private`, `ServerSideEncryption => AES256`, SSRF-safe HTTPS download).
- **Admin-Only Playback Endpoint**: `GET /api/v1/admin/calls/{call}/recording` (`auth:sanctum` + `RecordingPolicy`) issues 5-minute presigned S3 URLs strictly to active `super_admin` or same-branch `branch_admin`. Employee-facing `CallResource` never exposes recording metadata or URLs.
- **Setup, Preflight & Retention**:
  ```bash
  ./scripts/setup-aws.sh --check
  ./scripts/setup-aws.sh --preflight
  ./scripts/setup-aws.sh --demo-recording
  ./scripts/setup-aws.sh --iam-template
  ```
  See [docs/recordings-b11-setup.md](docs/recordings-b11-setup.md) for IAM least-privilege policy setup, presigned URL security, consent checklist, and retention purging (`recordings:purge-expired`).

---

## Demo Tools, AWS Staging Readiness, Hardening & Runbook (B12–B15)

- **B12 Demo Administration Commands**: `demo:create-employee`, `demo:assign-lead`, `demo:reset-calls`, `demo:prepare`.
- **B13 AWS Deployment Readiness (`ap-south-1`)**: [docker-compose.prod.yml](docker-compose.prod.yml), [docker/nginx/production.conf.template](docker/nginx/production.conf.template), `.env.production.example`, `./scripts/deploy-prod.sh`, `./scripts/backup-db-s3.sh`, `./scripts/restore-db-s3.sh`, `./scripts/setup-tls.sh`, and [docs/aws-b13-deployment.md](docs/aws-b13-deployment.md).
- **B14 Hardening & Observability**: `POST /calls` rate limit (`10/min`), `X-Request-Id` logging context, scheduled webhook/reminder/recording-retention recovery, `./scripts/security-scan.sh`, and [SECURITY_CHECKLIST.md](SECURITY_CHECKLIST.md).
- **B15 Automated Demo, Reset & Mobile Handoff**:
  ```bash
  ./scripts/demo-all.sh        # Full 12-stage automated E2E demo (safe cleanup + .env restore)
  ./scripts/reset-demo.sh      # Reset synthetic demo state in seconds
  ```
  See [DEMO_RUNBOOK.md](DEMO_RUNBOOK.md) and [FRONTEND_HANDOFF.md](FRONTEND_HANDOFF.md).
