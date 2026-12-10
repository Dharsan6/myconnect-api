# MY CONNECT — Member A (Flutter / Android) Backend Handoff Guide

## 1. Current Backend Readiness
- **Backend API & Local Infrastructure**: Completed and verified (`B0`–`B15` backend code, SQLite & MySQL 8 suites, Spectator OpenAPI contract validation, real local Reverb WebSocket delivery, and automated end-to-end demo).
- **Joint Mobile Acceptance Status**: **Pending** physical Flutter/Android app end-to-end test execution against [shared/ACCEPTANCE_TESTS.md](../shared/ACCEPTANCE_TESTS.md).

---

## 2. Backend URLs & Connectivity

| Environment | REST Base URL | Reverb WebSocket |
|---|---|---|
| **Android Emulator (Docker local)** | `http://10.0.2.2/api/v1` | `ws://10.0.2.2:8080` |
| **Physical Android on USB (`adb`)** | Run `adb reverse tcp:80 tcp:80 && adb reverse tcp:8080 tcp:8080` then use `http://127.0.0.1/api/v1` | `ws://127.0.0.1:8080` |
| **ngrok Staging Tunnel (local HTTPS)** | `https://<ngrok-domain>.ngrok-free.app/api/v1` | Configure `WSS` or staging domain |
| **AWS Staging (`ap-south-1`, B13)** | `https://<your-domain>/api/v1` | `wss://<your-domain>` (port `443`) |

API Contract (Single Source of Truth):
- [contract/openapi.yaml](contract/openapi.yaml)
- [contract/CONVENTIONS.md](contract/CONVENTIONS.md)

---

## 3. REST Endpoints for Flutter Client

### Authentication & Profile
- `POST /api/v1/auth/activate` — Activate account with `employee_identifier`, 8-char `activation_code`, `password`, `password_confirmation`, `device_name`
- `POST /api/v1/auth/login` — Sign in (returns bearer `token` + `user`)
- `POST /api/v1/auth/logout` — Revoke current Sanctum token & optionally remove FCM `device_token`
- `GET /api/v1/me` — Returns current `Profile` including computed `availability` (`available | unavailable | on_a_call`) and `pending_call_id`
- `PATCH /api/v1/me/availability` — Client may send `available` or `unavailable` (`on_a_call` is server-computed only)
- `POST /api/v1/me/devices` / `DELETE /api/v1/me/devices` — Register or remove FCM token (`platform: android | ios | web`)

### Workspace, Leads & Follow-Ups
- `GET /api/v1/me/today` — Returns `pending_outcome`, `assigned_leads`, `callbacks_due_today`, `overdue_follow_ups`
- `GET /api/v1/me/activity?range=today|week|month` — Returns `outbound_calls`, `answered_calls`, `completed_follow_ups`, `conversions`, `recent_calls`
- `GET /api/v1/leads?q=...&status=...&cursor=...` — Masked customer phones in list responses
- `GET /api/v1/leads/{id}` / `GET /api/v1/customers/{id}` / `GET /api/v1/customers/{id}/interactions`
- `GET /api/v1/follow-ups?status=...&cursor=...` & `PATCH /api/v1/follow-ups/{id}` (`action: complete | reschedule`)

### Calls & Mandatory Dispositions
- `POST /api/v1/calls` — Start call with UUID `client_request_id` and **one** of `lead_id`, `follow_up_id`, or E.164 `phone` (`201` created, `200` idempotent retry, `409 DISPOSITION_REQUIRED` with `details.pending_call_id`, `409 EMPLOYEE_BUSY`, `429 RATE_LIMITED` >10/min)
- `GET /api/v1/calls` & `GET /api/v1/calls/{id}` (employee-facing `CallResource` intentionally omits recordings/provider IDs)
- `PUT /api/v1/calls/{id}/disposition` — Required after customer-answered calls (`interested`, `not_interested`, `converted`, `wrong_number`, `callback_requested` with future ISO-8601 `callback_at`)

---

## 4. Push Notifications (FCM HTTP v1) & Reverb WebSockets

### Firebase Cloud Messaging Payload
All pushes are **high-priority Android data-only** messages with zero personal data:
```json
{
  "type": "lead_assigned | follow_up_due | missed_call | pending_outcome | inbound_call",
  "id": "<record_id>"
}
```
Upon receipt, Flutter should fetch the authoritative record/state from the REST API (`/api/v1/me/today`, `/api/v1/leads/{id}`, etc.).

### Laravel Reverb WebSockets (Pusher Protocol)
- **Local App Key**: Check `.env` `REVERB_APP_KEY` (default local: `local-reverb-key`; `REVERB_APP_SECRET` remains server-only).
- **Channel**: `private-employee.{user.id}`
- **Auth Endpoint**: `POST <REST Base>/../broadcasting/auth` with header `Authorization: Bearer <sanctum_token>`.
- **Events (payload strictly `{"id":"<record_id>"}`)**:
  - `call.updated`
  - `call.disposition_required`
  - `follow_up.changed`
  - `lead.assigned`
  - `inbound.alert`
- **Reconnect Sync Rule**: Always call `GET /api/v1/me/today` when the app resumes or WebSocket reconnects.

---

## 5. Remaining Joint Acceptance Tasks (`shared/ACCEPTANCE_TESTS.md`)
1. Point Flutter staging build to backend HTTPS URL (`API_MODE=live`).
2. Test Physical Phone 1 (Employee Android) + Phone 2 (Customer): outbound call leg sequencing, closed-app recovery of `pending_call_id`, inbound IVR extension routing (`app open`, `background`, `closed`), missed-call callback deduplication, and cross-client `DISPOSITION_REQUIRED` blocking.
