# MY CONNECT — Laravel Reverb & Real-Time WebSockets Guide (B10)

> **Security notice:** `REVERB_APP_SECRET` stays strictly private on the backend (`.env`). Only `REVERB_APP_KEY`, host, port, and scheme are configured in mobile clients. Always treat WebSocket events as lightweight invalidation/refresh signals — re-fetch authoritative state over Sanctum REST APIs.

---

## 1. Real-Time Architecture & Docker Networking

- **Docker Internal Publishing (`app` & `worker` -> `reverb`)**: Backend queues (`QUEUE_CONNECTION=redis`) dispatch `ShouldBroadcast` jobs after DB commits (`$afterCommit = true`, `$tries = 3`, `$backoff = [5, 30]`). Inside Docker, PHP connects to `http://reverb:8080` (`REVERB_HOST=reverb`, `REVERB_PORT=8080`, `REVERB_SCHEME=http`).
- **Local Host / Emulator WebSocket Connection**: Clients connect to `ws://localhost:8080/app/${REVERB_APP_KEY}?protocol=7&client=js&version=8.4.0` (Android emulator: `ws://10.0.2.2:8080/app/...`).
- **Production WSS Reverse Proxy (`B13`)**: See [docker/nginx/production-wss.conf.example](../docker/nginx/production-wss.conf.example) for Nginx TLS 1.2/1.3 `Upgrade`/`Connection` WebSocket proxying to `reverb:8080` over `wss://` (`port 443`, `scheme https`, `REVERB_ALLOWED_ORIGINS` locked down, `REVERB_APP_MAX_CONNECTIONS=1000`).

---

## 2. Private Channel Authentication (`POST /broadcasting/auth`)

- Registered via `withBroadcasting(..., ['middleware' => ['auth:sanctum']])` in `bootstrap/app.php`.
- Channel rule in `routes/channels.php`:
  - Channel definition: `'employee.{id}'` -> Pusher/Reverb wire channel name: **`private-employee.{id}`**.
  - Strictly enforces `$user->is_active && (string) $user->id === (string) $id` across **all roles** (`super_admin`, `branch_admin`, `team_leader`, `employee`).
  - Unauthenticated or revoked tokens receive HTTP `401 UNAUTHENTICATED`; cross-employee / cross-branch channel attempts receive HTTP `403 FORBIDDEN`.
- **Logout / Token Revocation Behavior**: Revoking a Sanctum token immediately blocks all subsequent `POST /broadcasting/auth` handshake/reconnect requests (`HTTP 401`). Because Reverb sessions are lightweight signaling connections carrying identifier-only payloads (never PII) and mobile clients immediately call `disconnect()` on logout, any pre-existing socket disconnects cleanly and cannot access REST APIs to fetch details.

---

## 3. Supported Real-Time Events & Identifier-Only Payloads

Every event broadcasts strictly `{ "id": "<record_id>" }` — zero customer names, phone numbers, notes, or provider IDs (`contract/CONVENTIONS.md` §6):

| Event (`broadcastAs`) | Trigger | Target Channel | Mobile Action |
|---|---|---|---|
| `call.updated` | Outbound reserve (`StartOutboundCall`), `StartPlivoCall`, Plivo webhooks, `SaveCallDisposition` | `private-employee.{employee_id}` | Refetch `GET /api/v1/calls/{id}` & `GET /api/v1/me` |
| `call.disposition_required` | Customer/employee connected (`disposition_required=true`, unsaved) | `private-employee.{employee_id}` | Open Outcome form for `id` |
| `follow_up.changed` | Follow-up created (`CallbackRequested` / `MissedCall`), completed, rescheduled, or reassigned | `private-employee.{assigned_to}` (never branch/org queue) | Refetch `GET /api/v1/follow-ups` & `GET /api/v1/me/today` |
| `lead.assigned` | Lead assigned/reassigned via `AssignLead` | `private-employee.{assignedToUserId}` | Refetch `GET /api/v1/leads/{id}` |
| `inbound.alert` | Incoming Plivo call routed to eligible employee (`PlivoInboundWebhookController`) | `private-employee.{employee_id}` | Show incoming alert + refetch `GET /api/v1/calls/{id}` |

---

## 4. Reverb WebSockets vs Firebase FCM Push

- **Firebase FCM (`B9`, background / closed app)**: Wakes up the Android handset via high-priority OS-level data messages (`{"type": "...", "id": "..."}`) when the socket is inactive.
- **Laravel Reverb (`B10`, active/foreground app)**: Streams sub-second live updates (`call.updated`, `call.disposition_required`, `follow_up.changed`, `lead.assigned`, `inbound.alert`) on `private-employee.{id}` while the workspace is open.
- **Offline Fallback & Reconnection**: Because WebSockets can miss frames on mobile network drops, the mobile app **must re-fetch** `GET /api/v1/me/today` and `GET /api/v1/me` immediately upon WebSocket reconnect and app resume.

---

## 5. Mobile Client Configuration (Member A)

- **Auth endpoint**: `POST /broadcasting/auth` with header `Authorization: Bearer <sanctum_token>`.
- **Local testing values**:
  - `scheme`: `ws` (`wss` in production)
  - `host`: `10.0.2.2` (Android emulator) or LAN IP / staging domain
  - `port`: `8080` (`443` behind TLS Nginx in production)
  - `appKey`: `REVERB_APP_KEY` (`local-reverb-key` in local `.env.example`; **never** embed `REVERB_APP_SECRET`)
  - Channel name to subscribe: `private-employee.{userId}`

---

## 6. Local Verification & Demonstration Commands

```bash
# Check Reverb configuration, Docker service & /broadcasting/auth Sanctum protection
./scripts/setup-reverb.sh --check

# Run B10 channel authorization & broadcasting Pest tests
./scripts/setup-reverb.sh --preflight

# Execute REAL WebSocket connection + auth + event delivery demo against myconnect-reverb
./scripts/setup-reverb.sh --demo
```
