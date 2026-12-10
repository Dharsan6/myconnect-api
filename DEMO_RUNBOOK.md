# MY CONNECT — Demo Runbook & Architecture Overview (`B15`)

## 1. Quick Startup & One-Command Demo

Start all 6 local Docker services (`app`, `nginx`, `mysql`, `redis`, `worker`, `reverb`):

```bash
docker compose up -d
```

Run the complete automated 18-step demonstration (safe synthetic records, auto-cleaned, real Reverb WebSockets, B7 HTTP proof, synthetic B11 recording access):

```bash
./scripts/demo-all.sh
```

Verify health endpoint:

```bash
curl -s http://localhost/api/v1/health
# {"status":"ok"}
```

---

## 2. Demo Accounts, Extensions & Secure Credential Setup

Never hardcode real passwords or production secrets in documentation. Local synthetic demo structure created by `DemoSeeder`:

| Role | Branch | Identifier | Extension | Notes |
|---|---|---|---|---|
| `super_admin` | Org-wide | `SA001` / `superadmin@myconnect.test` | `000` | Org queue & cross-branch admin access |
| `branch_admin` | Bengaluru South (`BLR`) | `BA100` / `admin.blr@myconnect.test` | `100` | Branch 1 admin + recording access |
| `team_leader` | Bengaluru South (`BLR`) | `TL110` / `leader.blr@myconnect.test` | `110` | Team lead |
| `employee` | Bengaluru South (`BLR`) | `EMP101` / `emp101@myconnect.test` | `101` | Override phone via `DEMO_EMPLOYEE_101_PHONE` |
| `employee` | Bengaluru South (`BLR`) | `EMP102` / `emp102@myconnect.test` | `102` | Override phone via `DEMO_EMPLOYEE_102_PHONE` |
| `branch_admin` | Mumbai West (`MUM`) | `BA200` / `admin.mum@myconnect.test` | `200` | Branch 2 admin (cross-branch isolation demo) |
| `employee` | Mumbai West (`MUM`) | `EMP201` / `emp201@myconnect.test` | `201` | Override phone via `DEMO_EMPLOYEE_201_PHONE` |
| `employee` | Mumbai West (`MUM`) | `EMP202` / `emp202@myconnect.test` | `202` | Override phone via `DEMO_EMPLOYEE_202_PHONE` |

Generate a fresh demo employee + 72-hour activation code, prepare demo tasks/calls, or assign leads:

```bash
docker compose exec app php artisan demo:create-employee 1 "Demo Agent" +919000000199
docker compose exec app php artisan demo:assign-lead <leadId> <userId>
docker compose exec app php artisan demo:prepare --branch=1
```

---

## 3. Reset Demo Data in Under One Minute

Clear leftover synthetic demo state or unblock an employee without resetting the dev database:

```bash
./scripts/reset-demo.sh              # Cleans demo-prep records + restarts worker caches
./scripts/reset-demo.sh <userId>     # Also clears active/pending calls for <userId>
```

---

## 4. Manual Demo Flow & Expected API Responses

1. **Activate / Login (`POST /api/v1/auth/login`)**: Returns `{ "token": "<sanctum-token>", "user": { ... } }`.
2. **Workspace (`GET /api/v1/me`, `GET /api/v1/leads`, `GET /api/v1/me/today`)**: Masked phones (`+91 98••• ••210`), assigned leads sorted by `next_action_at`, pending outcome `null`.
3. **Outbound Call (`POST /api/v1/calls`)**: First call returns `201 {"id":"...","status":"reserved",...}`; retry with same `client_request_id` returns `200`; second call while `disposition_required = true` returns `409 DISPOSITION_REQUIRED` with `details.pending_call_id`.
4. **Disposition (`PUT /api/v1/calls/{id}/disposition`)**: Saves disposition + creates Follow-up + logs Interaction atomically (`200 OK`) and unblocks future calls.
5. **Reverb Real-Time & FCM Push**: Emits `{ "id": "<record-id>" }` only (zero PII) on `private-employee.{id}` and FCM `data` payload `{"type":"...","id":"..."}`.
6. **Admin Recording Playback (`GET /api/v1/admin/calls/{call}/recording`)**: `200` with 5-minute presigned URL for active `branch_admin`/`super_admin`; `403 FORBIDDEN` for `employee` and `team_leader`.

---

## 5. Logs to Tail & Webhook Duplicate Replay Test

Tail API, queue worker, and Reverb logs live:

```bash
docker compose logs -f app worker reverb
```

Replay a signed webhook against local/staging for duplicate-deduplication verification:
- Re-send the identical Plivo V3 `X-Plivo-Signature-V3` + `X-Plivo-Signature-V3-Nonce` POST request captured in Plivo Console / Postman (`POST /webhooks/plivo/inbound/dial-result` or `/outbound/dial-action`), or run:
  ```bash
  ./scripts/test-plivo-outbound-acceptance.sh --preflight
  ./scripts/test-plivo-inbound-acceptance.sh --preflight
  ```

---

## 6. Architecture Overview (Presentation Summary)

- **Stack**: Laravel API (PHP-FPM 8.3) + Nginx TLS/WSS proxy + MySQL 8 (InnoDB row locks) + Redis 7 queues + Laravel Reverb WebSockets + Plivo Voice + FCM HTTP v1 + Private AWS S3 (`ap-south-1`).
- **Outbound Two-Leg Call Flow**: Employee taps Call -> `StartOutboundCall` locks `users` row (`lockForUpdate`), checks idempotency/pending disposition/busy state -> commits `reserved` call -> Redis worker (`StartPlivoCall`, `$tries=1`, no SDK retries) calls employee registered phone -> Plivo hits signed `/webhooks/plivo/outbound/answer` -> Laravel returns `<Dial>` XML dialing customer with central outbound caller ID.
- **Inbound IVR & Missed-Call Flow**: Caller dials central inbound number -> `/webhooks/plivo/inbound/answer` returns `<GetInput>` -> `/webhooks/plivo/inbound/extension` atomically checks availability & active calls, then dials employee's server-resolved phone -> unanswered/busy creates strictly one missed-call callback (`UNIQUE(source_call_id)`).
- **Security**: `BranchScope` tenant isolation, Policies on every model, Plivo V3 HMAC signatures, private S3 storage with SSRF-validated ingestion and 5-min admin-only presigned URLs, ID-only Reverb/FCM payloads.

---

## 7. Live Cloud Requirements & Troubleshooting

- **Before live Plivo PSTN calls**: Run `./scripts/ngrok-tunnel.sh --start` (local) or deploy EC2 TLS ([docs/aws-b13-deployment.md](docs/aws-b13-deployment.md)), configure `PLIVO_AUTH_ID`, `PLIVO_AUTH_TOKEN`, `PLIVO_INBOUND_NUMBER`, `PLIVO_OUTBOUND_NUMBER`, `PLIVO_WEBHOOK_BASE_URL`, sync Voice App (`./scripts/setup-plivo.sh --sync-voice-app`), then enable `PLIVO_LIVE_ENABLED=true`.
- **Queue worker not picking up changes**: Run `docker compose exec worker php artisan queue:restart`.
- **Health returns 502 / connection error**: Run `docker compose ps` and `docker compose logs app nginx`.
