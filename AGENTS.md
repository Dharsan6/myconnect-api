# AGENTS.md — MY CONNECT backend (Laravel, MySQL 8, Redis, Reverb, Plivo)

> Place this file at the repo root of `myconnect-api`. For Claude Code, copy it to `CLAUDE.md`.
> Read it fully before every task. Also read `contract/CONVENTIONS.md` and `contract/openapi.yaml`.
> The API must match the contract exactly. Do not add, rename or remove fields on your own.

## 1. What we are building

The server side of the MY CONNECT telecaller app. It serves the Flutter mobile app and shares
data with the web app. One central telephony account (Plivo) with exactly **two** virtual numbers:
one inbound, one outbound. Branches share them. Branch data is isolated.

Responsibilities: employee auth and activation, leads and customers, call orchestration through
Plivo, webhooks, dispositions, follow-ups and callback tasks, push notifications (FCM),
realtime events (Reverb), call recordings in private S3, and activity counts.

## 2. Tech stack (fixed)

| Concern | Technology |
|---|---|
| Framework | Laravel (current stable), PHP 8.3+ |
| Auth | Laravel Sanctum personal access tokens (mobile) |
| Database | MySQL 8 (InnoDB, utf8mb4) |
| Cache / queues | Redis (`QUEUE_CONNECTION=redis`, cache store `redis`) |
| Realtime | Laravel Reverb (Pusher protocol), private channels |
| Telephony | Plivo (`plivo/plivo-php` SDK, Voice API and XML) |
| Push | Firebase Cloud Messaging (e.g. `kreait/laravel-firebase`) |
| Files | Private S3-compatible bucket via Laravel Filesystem |
| Tests | Pest (or PHPUnit), `hotmeteor/spectator` for OpenAPI contract tests |
| Hosting | AWS (ap-south-1), Docker Compose on EC2 or Lightsail for the prototype |

Ask before adding any other package.

## 3. Conventions

- API routes under `/api/v1` in `routes/api.php`. Thin controllers; logic in `app/Actions` or
  `app/Services`. Validation in Form Requests. Output shaping in API Resources that match the
  OpenAPI schemas exactly.
- All errors use the contract envelope (`error.code`, `error.message`, `error.details`). Implement a
  single exception handler for this, with domain exceptions such as `DispositionRequired`,
  `EmployeeBusy`.
- IDs are strings in JSON. Timestamps UTC ISO-8601. Phones stored in E.164.
- Enums as PHP backed enums mirroring `contract/CONVENTIONS.md` section 3.
- Time: use `Carbon` in UTC everywhere; convert only at the edge.
- Never log tokens, Plivo credentials, full phone numbers, or webhook bodies containing them
  (mask or hash).

## 4. Branch isolation and authorization (critical)

- Every tenant-owned model (`Lead`, `Customer`, `Call`, `FollowUp`, `Interaction`, `Recording`)
  has `branch_id` and uses a global scope restricting it to the signed-in user's branch, unless
  the user is `super_admin`.
- Add policies for every record. Employees see only records assigned to them (leads, follow-ups)
  or their own calls. Team leaders see their team. Branch admins see their branch.
- Cross-branch access returns 403 or 404 per the contract.
- Private Reverb channel authorization checks the user id in `private-employee.{id}`.
- Employee API responses never contain recording data or provider IDs.
- Write a test for every policy, including a second-branch employee trying direct URLs.

## 5. Call rules (critical)

1. **One code path for every outbound call**, whether from the mobile app or the web app: a
   service `StartOutboundCall` used by both controllers.
2. **Atomic reservation** inside a DB transaction:
   - lock the employee row (`lockForUpdate`);
   - if a call with the same `(employee_id, client_request_id)` exists, return it (HTTP 200);
   - if the employee has a call with `disposition_required = true` and no saved disposition,
     throw `DispositionRequired(pending_call_id)` -> HTTP 409;
   - if the employee has an active call (`reserved`, `connecting`, `answered`), throw
     `EmployeeBusy` -> HTTP 409;
   - otherwise create the call (`status = reserved`).
   Add a unique index on `(employee_id, client_request_id)`.
3. Only after the transaction commits, ask Plivo to ring the **employee's registered phone first**.
   When the employee answers, Plivo requests `answer_url`; Laravel returns `<Dial>` XML that
   connects the customer using the **central outbound number** as caller ID.
4. **`answered` means the customer leg answered.** Track both legs by provider call UUID.
5. The technical result (`CallStatus`) and the business outcome (`Disposition`) are separate.
6. After a connected customer conversation, set `disposition_required = true`. Busy, unanswered
   and failed attempts are logged with their technical result and do not require a disposition.
7. `PUT /calls/{id}/disposition` writes the disposition, a timeline interaction, and any requested
   callback follow-up in **one transaction**, then clears the block and dispatches events.
8. The server derives employee, branch, registered endpoint and caller ID from the authenticated
   user and server config. The client sends none of them.

## 6. Webhook rules (critical)

- Plivo webhook routes live under `/webhooks/plivo/*`, outside Sanctum, and are protected by a
  middleware that validates the **Plivo V3 signature** with the SDK helper (check the current
  SDK docs for the exact method and headers). Invalid -> 403, no processing.
- Handlers must be **idempotent**: store every event in `webhook_events` with a unique key from
  provider call UUID + event type + status (+ sequence or timestamp when provided). A duplicate
  returns 200 immediately.
- Do heavy work in queued jobs (Redis). Respond to Plivo quickly.
- Missed inbound call -> exactly **one** callback task per missed call (unique key on the provider
  call UUID), even when Plivo retries.
- Do not trust request parameters for identity. Resolve the call by provider UUID.

## 7. Recordings

- Eligible connected calls are recorded. Start recording using the Plivo mechanism confirmed in
  the current docs (Record API or Record XML) and handle the recording-ready callback.
- Store files in a **private** S3 bucket (no public ACLs). Save only the key in `recordings`.
- Only authorized admin endpoints may issue a short-lived presigned URL. Employees never see
  recordings or links.

## 8. Notifications and realtime

- FCM: data-only, high priority, payload **only** `{ "type": "...", "id": "..." }` (types in
  CONVENTIONS section 5). Send from queued jobs. Remove invalid tokens on FCM error.
- Reverb: broadcast events `call.updated`, `call.disposition_required`, `follow_up.changed`,
  `lead.assigned`, `inbound.alert` on `private-employee.{id}` with `{ "id": "..." }` only.
- Pushes and events are conveniences; the REST API must always return the true current state.

## 9. Commands

```bash
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan migrate --seed
docker compose exec app php artisan test            # Pest
docker compose exec app php artisan queue:work redis --tries=3
docker compose exec app php artisan reverb:start
```

## 10. Security and secrets

- All secrets in `.env` (Plivo auth id/token, numbers, FCM service account path, AWS keys,
  Reverb keys). Commit only `.env.example` with placeholders.
- HTTPS only in staging and production. Throttle `/auth/*` (5/min per IP + identifier).
- Never paste secrets into an AI chat.
- Use synthetic CRM data and designated test numbers for every live Plivo test.

## 11. Definition of done (every task)

1. Pest tests added and passing (`php artisan test`), including at least one authorization or
   idempotency test where relevant.
2. Responses validated against `contract/openapi.yaml` with Spectator.
3. No N+1 queries on list endpoints (eager load).
4. Migration is reversible; seeders still work.
5. Small, focused commit with a clear message.

## 12. Working agreement for the AI tool

- Work on **one prompt from PROMPTS.md at a time**. Do not implement later prompts early.
- If the contract is missing something, stop and say so. Do not invent fields.
- Do not modify `contract/` files. Propose changes as text for a contract PR.
- When Plivo behavior is uncertain, say so and tell me which Plivo doc page or console test to use
  rather than guessing parameter names.
- Explain every command and how to verify the result.

---

<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>
