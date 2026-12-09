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

Run the Pest test suite:

```bash
docker compose exec app php artisan test
```

Validate the shared OpenAPI contract (`contract/openapi.yaml`) with Spectator:

```bash
docker compose exec app php artisan spectator:validate --spec=openapi.yaml
```
