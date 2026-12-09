# MY CONNECT — API Conventions (shared by mobile and backend)

Base path: `/api/v1`. JSON only. Authentication: `Authorization: Bearer <token>` (Laravel Sanctum
personal access token) on every route except `POST /auth/activate` and `POST /auth/login`.

## 1. Errors

Every non-2xx response uses this envelope:

```json
{ "error": { "code": "DISPOSITION_REQUIRED", "message": "Save the pending outcome first.",
             "details": { "pending_call_id": "123" } } }
```

| HTTP | code | When |
|---|---|---|
| 401 | `UNAUTHENTICATED` | Missing, invalid, or expired token |
| 403 | `FORBIDDEN` | Record exists but the caller lacks access (e.g. another branch) |
| 404 | `NOT_FOUND` | Record does not exist. The backend may return 404 for cross-branch lookups; mobile treats 403 and 404 both as "not available" |
| 409 | `DISPOSITION_REQUIRED` | Outbound call blocked; `details.pending_call_id` is set |
| 409 | `EMPLOYEE_BUSY` | Employee already has an active call |
| 422 | `VALIDATION_FAILED` | `details.fields` = `{ "field": ["message"] }` |
| 429 | `RATE_LIMITED` | Login or activation throttling |
| 500 | `SERVER_ERROR` | Unexpected |

## 2. Data formats

- Timestamps: UTC ISO-8601 with `Z` (e.g. `2026-12-09T08:30:00Z`). The app converts to IST for display.
- Phone numbers: E.164 (`+919876543210`).
- IDs: strings (opaque). Never assume numeric.
- Pagination: cursor style. Request `?limit=20&cursor=<opaque>`. Response
  `{ "data": [...], "next_cursor": "<opaque>|null" }`. Default limit 20, max 50.
- Sorting: the server decides; each list states its sort in the OpenAPI description.

## 3. Enums (exact string values)

| Name | Values |
|---|---|
| `CallStatus` (technical) | `reserved`, `connecting`, `answered`, `busy`, `unanswered`, `failed`, `ended` |
| `CallDirection` | `outbound`, `inbound` |
| `Disposition` (business) | `interested`, `not_interested`, `converted`, `wrong_number`, `callback_requested` |
| `FollowUpStatus` | `scheduled`, `overdue`, `completed`, `rescheduled` (`overdue` is computed by the server) |
| `Availability` | `available`, `unavailable`, `on_a_call` (`on_a_call` is set by the backend only) |
| `LeadStatus` | `new`, `contacted`, `interested`, `callback_pending`, `converted`, `not_interested`, `wrong_number` |
| `Role` | `super_admin`, `branch_admin`, `team_leader`, `employee` |

Rule: technical status (`CallStatus`) and business outcome (`Disposition`) are separate fields.
`answered` means the **customer leg** answered.

## 4. Calls

- `POST /calls` body: `{ "lead_id": "...", "client_request_id": "<uuid>" }`, or
  `{ "follow_up_id": "...", "client_request_id": "<uuid>" }` to call back a follow-up or missed-call
  task (the server resolves the number, so the app never needs an unmasked number), or, for manual dial,
  `{ "phone": "+91...", "client_request_id": "<uuid>" }`. Exactly one of `lead_id` / `follow_up_id` / `phone`.
- The app generates `client_request_id` once per tap and **reuses it on retry**.
  A repeat with the same id returns the existing call (HTTP 200, not 201).
- The server derives employee, branch, registered endpoint, and caller ID from the token.
  The client never sends them.
- `disposition_required` (bool) on a call means the outcome must be saved before the next outbound call.
- `PUT /calls/{id}/disposition` body:
  `{ "disposition": "callback_requested", "notes": "...", "callback_at": "2026-12-10T09:00:00Z" }`.
  `callback_at` is **required** when disposition is `callback_requested`, otherwise omitted.
- Employee responses **never** include recording URLs or provider IDs.

## 5. Push notifications (FCM)

Data-only payload, high priority. It contains **only** an event type and a record id:

```json
{ "type": "pending_outcome", "id": "123" }
```

| `type` | `id` refers to | App opens |
|---|---|---|
| `lead_assigned` | lead | Lead detail |
| `follow_up_due` | follow-up | Follow-up detail |
| `missed_call` | follow-up (callback task) | Follow-up detail |
| `pending_outcome` | call | Outcome form |
| `inbound_call` | call | Inbound alert screen (caller match or "Unknown caller") |

The app always re-fetches current data through the API after a push.

## 6. Realtime (Laravel Reverb, Pusher protocol)

Private channel per employee: `private-employee.{userId}`. Auth endpoint: `POST /broadcasting/auth`
with the bearer token. Events carry `{ "id": "..." }` only; the app refetches through REST:

`call.updated`, `call.disposition_required`, `follow_up.changed`, `lead.assigned`, `inbound.alert`.

Realtime is a convenience. Everything must also work with REST polling and push alone.

## 7. Security rules both sides follow

1. Branch isolation on every query and every private channel.
2. Employee APIs never expose recordings, provider credentials, or other branches' data.
3. The backend derives identity-related values; the client sends none.
4. Push payloads carry no personal data.
5. Webhooks are signature-validated and idempotent.

## 8. Versioning

Additive changes are allowed (new optional fields, new endpoints). Renames, removals, or
enum changes need a contract PR approved by both members and a line in `CHANGELOG.md`.
