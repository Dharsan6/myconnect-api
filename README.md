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
