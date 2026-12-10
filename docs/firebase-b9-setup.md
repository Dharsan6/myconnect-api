# MY CONNECT — Firebase Cloud Messaging & Scheduled Reminders Guide (B9)

> **Security notice:** Keep `FIREBASE_LIVE_ENABLED=false` during local development and automated testing unless explicitly testing on a physical device. Never commit `storage/app/private/firebase-credentials.json`, complete FCM tokens, or `.env` files to Git.

---

## 1. Notification Architecture

MY CONNECT uses **`kreait/laravel-firebase`** (`kreait/firebase-php` v8+, **FCM HTTP v1 API** via Google OAuth 2.0 service-account authentication). Legacy FCM server keys are not used.

- **Interface**: `App\Contracts\PushNotifier` (`sendToUser(User $user, PushNotificationType|string $type, string|int $id)`)
  - **Production adapter**: `App\Services\Push\FirebasePushNotifier` (active when `FIREBASE_LIVE_ENABLED=true`)
  - **Safe local no-op**: `App\Services\Push\NullPushNotifier` (default when `FIREBASE_LIVE_ENABLED=false`)
  - **Test double**: `App\Services\Push\FakePushNotifier` (for automated Pest tests and simulated `push:test` runs)
- **Async Delivery**: `App\Jobs\SendPushNotificationJob` runs on the existing Redis queue (`worker` container) with `$tries = 3`, `$backoff = [10, 60]`, and `$afterCommit = true`. Database transactions and locks complete **before** any Firebase HTTP call runs.
- **Stale Job & Reassigned Device Protection**: Right before dispatching to FCM, `SendPushNotificationJob` re-verifies that the target user is active, still owns the record/assignment (e.g., skipped if disposition was already saved or lead was reassigned), and queries only `device_tokens` currently owned by `user_id`.

---

## 2. Supported Notification Types & Exact Data-Only Payload

All pushes use **high-priority Android data-only FCM messages** containing **only**:

```json
{
  "type": "pending_outcome",
  "id": "123"
}
```

No `notification` title/body block and zero customer names, phone numbers, notes, or tokens are transmitted through FCM (`contract/CONVENTIONS.md` §5).

| `type` | Trigger | `id` refers to | Queue records suppressed? |
|---|---|---|---|
| `lead_assigned` | `AssignLead` -> `LeadAssigned` | `Lead` ID | Yes (employee assigned only) |
| `follow_up_due` | Scheduler 5-min window -> `FollowUpDue` | `FollowUp` ID | Yes (excludes `branch`/`organization` queues) |
| `missed_call` | `CreateMissedCallFollowUp` -> `MissedCallCreated` | `FollowUp` ID | Yes (excludes `branch`/`organization` queues) |
| `pending_outcome` | Connected call ends (`Ended`, `disposition_required=true`) or hourly >15m reminder | `Call` ID | Yes |
| `inbound_call` | `PlivoInboundWebhookController` routes incoming call -> `InboundCallReceived` | `Call` ID | Yes |

---

## 3. Device Token Registration API (B2 Reuse)

- `POST /api/v1/me/devices` (`{ "fcm_token": "<token>", "platform": "android|ios" }`) — upserts by `fcm_token`, transferring ownership cleanly when a physical handset switches user accounts.
- `DELETE /api/v1/me/devices` (`{ "fcm_token": "<token>" }`) or `POST /api/v1/auth/logout` (`{ "fcm_token": "<token>" }`) — deletes only tokens owned by the authenticated user.
- **Unregistered token cleanup**: When Firebase HTTP v1 confirms a token is `NotFound`/`UNREGISTERED`/`SenderIdMismatch` or invalid, `FirebasePushNotifier` deletes only that token scoped to `user_id`. Valid tokens experiencing `5xx`/timeout/`QuotaExceeded` errors remain intact for job retries.

---

## 4. Scheduled Reminders & Deduplication

`routes/console.php` schedules:

```php
Schedule::command('notifications:send-reminders')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();
```

Rules implemented atomically in `App\Services\Push\SendScheduledPushReminders`:
1. **`follow_up_due`**: Assigned, non-queue, non-completed follow-ups due within the next **5 minutes** (`due_at` between `now - 59s` and `now + 5m`). Atomically stamps `follow_ups.due_reminder_sent_at` under `lockForUpdate()` so each task notifies strictly **once**, even under concurrent cron runners.
2. **`pending_outcome` hourly reminders**: Unsaved required dispositions (`disposition_required = true AND disposition_saved_at IS NULL`) older than **15 minutes**, spaced at least **1 hour** apart, capped at **3 scheduled reminders per call** (`calls.pending_reminder_count < 3`), and automatically stopped as soon as `disposition_saved_at` is set.

> **Production Cron Note (B13):** Run `* * * * * cd /var/www/html && php artisan schedule:run >> /dev/null 2>&1` (or Docker `scheduler` container running `php artisan schedule:work`) alongside `php artisan queue:work redis --tries=3`.

---

## 5. Setup Automation & Local Testing Commands

Check Firebase readiness and install service-account JSON safely (`chmod 600`, gitignored):

```bash
./scripts/setup-firebase.sh --check
./scripts/setup-firebase.sh --install-json ~/Downloads/<firebase-adminsdk>.json
```

Run B9 Pest tests and simulated `push:test` demo:

```bash
./scripts/setup-firebase.sh --preflight
./scripts/setup-firebase.sh --demo-fake
docker compose exec app ./vendor/bin/pest -c phpunit.mysql.xml tests/MySql/B9SchedulerConcurrencyTest.php
```

Manual Artisan command (`push:test {userId} {type} {id}`):

```bash
# Safe simulated check (validates user, enum type, and record authorization)
docker compose exec app php artisan push:test 4 pending_outcome 1

# Live physical device check (requires FIREBASE_LIVE_ENABLED=true and interactive confirmation)
./scripts/setup-firebase.sh --enable-live --confirm
docker compose exec app php artisan push:test 4 pending_outcome 1 --live
./scripts/setup-firebase.sh --disable-live
```

---

## 6. Mobile Handoff Guide (Member A)

1. Immediately after login/activation (and on FCM `onTokenRefresh`), call `POST /api/v1/me/devices` with `{ "fcm_token": "...", "platform": "android" }`.
2. On logout, pass `"fcm_token"` to `POST /api/v1/auth/logout` (or call `DELETE /api/v1/me/devices`).
3. Configure Android FCM handler for **data-only** messages (`RemoteMessage.data` — no OS notification payload is sent, so `onMessageReceived` runs in foreground and background).
4. Route deep links using `data["type"]` & `data["id"]` and **re-fetch current state from the REST API**:
   - `lead_assigned` -> `GET /api/v1/leads/{id}`
   - `follow_up_due` or `missed_call` -> `GET /api/v1/follow-ups`
   - `pending_outcome` -> `GET /api/v1/calls/{id}` -> open `PUT /api/v1/calls/{id}/disposition`
   - `inbound_call` -> `GET /api/v1/calls/{id}` -> display incoming caller screen ("Unknown caller" when customer is null)
