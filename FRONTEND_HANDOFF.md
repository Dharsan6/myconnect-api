# MY CONNECT — Frontend Integration Handoff

This is the single integration reference for the Flutter/Android client. The API contract remains the source of truth: [contract/openapi.yaml](contract/openapi.yaml) and [contract/CONVENTIONS.md](contract/CONVENTIONS.md).

## Current status

- Backend milestones B0–B15 are implemented locally. Joint mobile acceptance remains pending until the Flutter app is connected to a real device and the shared acceptance checklist is run.
- Local readiness is verified by the health check below after the six-service stack has been started. Do not treat a simulated local flow as live-provider acceptance.
- Live Plivo, Firebase, AWS, TLS, and production deployment remain disabled pending credentials, account configuration, and explicit authorization. Local simulated flows must not be presented as live provider acceptance.

## Connect now

Start or confirm the six local services:

```bash
docker compose up -d
curl -fsS http://localhost/api/v1/health
```

| Client target | REST API base URL | Reverb connection | Notes |
|---|---|---|---|
| Backend host | `http://localhost/api/v1` | `ws://localhost:8080` | Use for local browser/tools on this Mac. |
| Android Emulator | `http://10.0.2.2/api/v1` | `ws://10.0.2.2:8080` | `10.0.2.2` maps an Android emulator to the host machine. |
| Android phone on the same Wi-Fi | `http://<host-lan-ip>/api/v1` | `ws://<host-lan-ip>:8080` | On the Mac, run `ipconfig getifaddr en0` (or inspect the active Wi-Fi interface) and use the returned address. It can change between networks. |
| Android phone over USB | `http://127.0.0.1/api/v1` | `ws://127.0.0.1:8080` | First run `adb reverse tcp:80 tcp:80` and `adb reverse tcp:8080 tcp:8080`. |
| Authorized ngrok tunnel | `https://<ngrok-domain>.ngrok-free.app/api/v1` | Use the configured WSS/staging endpoint | Run `./scripts/ngrok-tunnel.sh --check-only`, then authorize and start only for needed HTTPS webhook testing. |
| Deployed AWS Mumbai environment | `https://<api-domain>/api/v1` | `wss://<api-domain>` on port `443` | Available only after the deployment guide has been completed and health has been verified. |

For a Wi-Fi-connected physical phone, Android cleartext HTTP may be blocked by the app's network-security configuration. Use the USB reverse route, an authorized HTTPS tunnel, or the deployed HTTPS API if cleartext is not allowed. Never expose the demo/internal routes through ngrok.

## Authentication and bearer tokens

All authenticated API calls require exactly this header:

```http
Authorization: Bearer <Sanctum token>
Accept: application/json
```

1. Create a synthetic account locally when a fresh one is needed. The command prints its one-time activation code once; do not commit or share the output.

   ```bash
   docker compose exec app php artisan demo:create-employee 1 "Demo Agent" +919000000199
   ```

2. Activate it with the printed employee code or email and activation code:

   ```http
   POST /api/v1/auth/activate
   Content-Type: application/json

   {
     "employee_identifier": "EMP...",
     "activation_code": "ONE_TIME_CODE",
     "password": "a-new-8-character-minimum-password",
     "password_confirmation": "a-new-8-character-minimum-password",
     "device_name": "Android device model"
   }
   ```

   The response contains `token` and the authenticated `user`. Store the token using the platform's secure storage.

3. Use `POST /api/v1/auth/login` with `employee_identifier`, `password`, and `device_name` after activation. On logout, call `POST /api/v1/auth/logout`, clear secure storage, and disconnect Reverb.

The demo preparation command creates a repeatable local workspace (employee, assigned/unassigned leads, customer, follow-up, and pending disposition) and prints its temporary local credentials:

```bash
docker compose exec app php artisan demo:prepare --branch=1
```

It is local/testing-only. Cleanup affects only explicitly tagged synthetic records:

```bash
./scripts/reset-demo.sh
```

## API integration rules

- Keep the `/api/v1` base path in one environment-specific configuration value. Do not construct endpoints with a second `/api/v1` segment.
- Treat every error as the contract envelope: `error.code`, `error.message`, `error.details`. A `409 DISPOSITION_REQUIRED` includes `details.pending_call_id`; show the outcome form and do not retry another call. `409 EMPLOYEE_BUSY` means an active reservation exists. `429 RATE_LIMITED` should honor the retry window.
- Send a UUID `client_request_id` for each user-intended outbound call and retain it until a definitive response. Retrying the same UUID is safe and returns the same call (`200` after the initial `201`).
- Use `PATCH /api/v1/me/availability` with `available` or `unavailable` only. `on_a_call` is server-computed.
- Register FCM after login with `POST /api/v1/me/devices`; remove it on logout with `DELETE /api/v1/me/devices?fcm_token=...`.
- Client API models must not expect provider identifiers or recording links from employee call endpoints. Recording playback is restricted to authorized administrators.

Key endpoints:

| Purpose | Method and path |
|---|---|
| Account/profile | `POST /auth/activate`, `POST /auth/login`, `POST /auth/logout`, `GET /me` |
| Workspace | `GET /me/today`, `GET /me/activity?range=today|week|month`, `PATCH /me/availability` |
| CRM | `GET /leads`, `GET /leads/{id}`, `GET /customers/{id}`, `GET /customers/{id}/interactions` |
| Tasks | `GET /follow-ups`, `PATCH /follow-ups/{id}` with `action: complete` or `reschedule` |
| Calling | `POST /calls`, `GET /calls`, `GET /calls/{id}`, `PUT /calls/{id}/disposition` |

All list filters, pagination, fields, enum values, and response schemas are defined by the OpenAPI contract; do not infer additional fields.

## Reverb real-time configuration

- Protocol: Pusher/Reverb.
- Local app key: `local-reverb-key` (or the non-secret `REVERB_APP_KEY` provided for the target environment). Never embed `REVERB_APP_SECRET`.
- Channel: `private-employee.{user.id}`.
- Authorizer: `POST /broadcasting/auth` on the API host root — for example `http://10.0.2.2/broadcasting/auth` — with the Sanctum bearer token. This endpoint is intentionally outside `/api/v1`.
- Use `ws` locally on port `8080`; use `wss` through production Nginx on port `443`.
- Event payloads deliberately contain only `{"id":"..."}`. On `call.updated`, `call.disposition_required`, `follow_up.changed`, `lead.assigned`, or `inbound.alert`, fetch the current resource via REST. Always refresh `GET /api/v1/me` and `GET /api/v1/me/today` after app resume or socket reconnect.

## FCM behavior

FCM is data-only and identifier-only:

```json
{"type":"lead_assigned | follow_up_due | missed_call | pending_outcome | inbound_call","id":"<record_id>"}
```

On receipt, retrieve the authoritative state from REST. Local development uses simulated notification checks; real FCM requires approved Firebase credentials and `FIREBASE_LIVE_ENABLED=true` only after a controlled live verification.

## CORS and browser clients

Native Android bearer-token clients do not require browser CORS. Browser-based clients must use an allowed origin configured in the backend environment and send bearer tokens; do not use wildcard production origins or cookie/Sanctum SPA authentication for the mobile API. Reverb allowed origins must likewise be restricted in production.

## Verification before a joint demo

```bash
# API and Reverb local readiness
curl -fsS http://localhost/api/v1/health
./scripts/setup-reverb.sh --check

# Full backend-only acceptance demonstration; uses only synthetic/local integrations
./scripts/demo-all.sh
```

Then run the shared mobile checks in [shared/ACCEPTANCE_TESTS.md](../shared/ACCEPTANCE_TESTS.md): activation, login, availability, CRM, outbound reservation/idempotency, pending disposition recovery, callback scheduling, physical inbound routing, notification recovery, branch isolation, and logout token revocation.

For deployment or live provider setup, use [docs/aws-b13-deployment.md](docs/aws-b13-deployment.md) and `./scripts/setup-integrations.sh --interactive`. These workflows intentionally stop before paid-resource creation or real PSTN calls without authorization.
