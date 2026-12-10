# MY CONNECT — Automated Setup & External Integrations Guide

This guide covers the idempotent automation scripts under `scripts/` for running local proofs, safely exposing webhooks via ngrok, configuring Plivo Voice APIs/DIDs, and preparing upcoming Firebase (B9) and AWS S3 (B11) credentials without provisioning billable cloud resources prematurely.

---

## 1. Quick Start (Safe Local Automation)

Run the guided prerequisite check, automated B7 Postman cross-client demo, and offline B6/B8 telephony preflight with **zero real phone calls** and **zero cloud changes**:

```bash
./scripts/setup-integrations.sh --all-safe
```

Individual commands:

| Command | Purpose |
|---|---|
| `./scripts/setup-integrations.sh --check` | Verifies local CLI tools, Docker containers, Redis, health endpoint, internal route lock, ngrok, Plivo, Firebase, and AWS readiness. |
| `./scripts/setup-integrations.sh --b7-demo` | Runs [MY-CONNECT-B7.postman_collection.json](postman/MY-CONNECT-B7.postman_collection.json) end-to-end against live Nginx/Laravel (`9/9` assertions), auto-cleans synthetic data, and restores `MYCONNECT_WEB_DEMO_ENABLED=false`. |
| `./scripts/setup-integrations.sh --preflight` | Verifies all 10 webhook routes reject unsigned requests (`HTTP 403`) and runs B6/B7/B8 telephony suites. |
| `./scripts/setup-integrations.sh --interactive` | Guided terminal walkthrough prompting only where human credentials or confirmation are needed. |

---

## 2. Expose Local Webhooks Safely with ngrok (B6 / B8 Live Prep)

Before starting a tunnel, `scripts/ngrok-tunnel.sh` verifies:
- `MYCONNECT_WEB_DEMO_ENABLED` is `false` (and `config('myconnect.web_demo_enabled') === false`) so `/internal/web/calls` is **never exposed publicly**.
- `GET /api/v1/health` returns `{"status":"ok"}`.
- Unsigned Plivo webhooks return `HTTP 403`.

Setup steps:
1. Create or open a free ngrok account at `https://dashboard.ngrok.com/get-started/your-authtoken` and copy your authtoken.
2. Save the authtoken silently (never pasted into git or logs):
   ```bash
   ./scripts/ngrok-tunnel.sh --configure-auth
   ```
3. Start the HTTPS tunnel and sync `PLIVO_WEBHOOK_BASE_URL` in `.env`:
   ```bash
   ./scripts/ngrok-tunnel.sh --start
   ```
4. Stop the tunnel when finished testing:
   ```bash
   ./scripts/ngrok-tunnel.sh --stop
   ```

---

## 3. Plivo Setup & Inbound Voice Application Automation (B6 / B8)

> **Safety rule:** `PLIVO_LIVE_ENABLED` remains `false` until you explicitly run `--enable-live --confirm`. Scripts never purchase phone numbers or place PSTN calls automatically.

1. Verify your account / KYC / verified sandbox caller IDs manually in `https://console.plivo.com/`.
2. Store credentials securely in untracked `.env` (token input is hidden):
   ```bash
   ./scripts/setup-plivo.sh --configure
   ```
3. Read-only verify credentials and number ownership:
   ```bash
   ./scripts/setup-plivo.sh --verify
   ```
4. Ensure ngrok is running (`./scripts/ngrok-tunnel.sh --start`), then idempotently create/update the `MY CONNECT Inbound` Voice Application and attach `PLIVO_INBOUND_NUMBER`:
   ```bash
   ./scripts/setup-plivo.sh --sync-voice-app
   ```
5. When ready for authorized physical handset acceptance tests:
   ```bash
   ./scripts/setup-plivo.sh --enable-live --confirm
   ./scripts/test-plivo-outbound-acceptance.sh --live --confirm-real-call
   ./scripts/test-plivo-inbound-acceptance.sh --live --confirm-real-call
   ./scripts/setup-plivo.sh --disable-live
   ```

---

## 4. Firebase Cloud Messaging Readiness (Upcoming B9)

Do not install `kreait/laravel-firebase` until B9 begins. To store and validate your downloaded Firebase service account JSON safely in `storage/app/private/firebase-credentials.json` (`chmod 600`, excluded from Git):

```bash
./scripts/setup-firebase.sh --check
./scripts/setup-firebase.sh --install-json ~/Downloads/<firebase-adminsdk>.json
```

---

## 5. AWS Private S3 Recordings Readiness (Upcoming B11)

`./scripts/setup-aws.sh --check` inspects `aws` CLI, region (`ap-south-1`), and bucket configuration read-only without creating billable resources. When implementing B11:

```bash
./scripts/setup-aws.sh --configure-credentials
./scripts/setup-aws.sh --provision-bucket --confirm-billable
```

Provisioning enforces **Public Access Block** (all 4 public locks), **SSE-S3 AES256** default encryption, and a **DenyInsecureTransport** TLS-only bucket policy.
