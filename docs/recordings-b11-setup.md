# MY CONNECT — B11: Secure Call Recordings & Private AWS S3 Storage

## 1. Overview

MY CONNECT records bridged outbound and inbound calls **only** when both flags below are explicitly enabled:

- `PLIVO_RECORDING_ENABLED=true`
- `PLIVO_RECORDING_CONSENT_CONFIRMED=true`

By default both remain `false` so no audio is recorded until organizational notice and consent policies are in place.

When enabled, `PlivoXmlBuilder` emits Plivo `<Record startOnDialAnswer="true" recordSession="true" ... callbackUrl=".../webhooks/plivo/recording" />` XML before `<Dial>`.

---

## 2. Asynchronous Ingestion & SSRF Controls

1. `POST /webhooks/plivo/recording` is protected by `VerifyPlivoSignature` (Plivo V3 HMAC-SHA256).
2. `PlivoRecordingWebhookController` validates `RecordingID`, `RecordUrl`, and call correlation inside a short database transaction without performing network I/O under locks.
3. `RecordingUrlValidator` enforces:
   - `https://` scheme only (no embedded credentials, no non-443 ports)
   - Allowlisted hostnames (`PLIVO_RECORDING_ALLOWED_HOSTS`, default `media.plivo.com,recordings.plivo.com,s3.amazonaws.com`)
   - Public-only DNS A/AAAA resolution (blocks loopback, RFC1918 private networks, AWS/cloud link-local `169.254.0.0/16`, CGNAT `100.64.0.0/10`, reserved ranges, and IPv4-mapped IPv6 addresses)
4. `IngestCallRecordingJob` (`ShouldQueue`, `ShouldQueueAfterCommit`, `$tries = 3`, backoff `[15, 60, 180]`) streams audio into a temporary file with HTTP redirects disabled (`allow_redirects => false`), checks size limits (`RECORDINGS_MAX_BYTES`, default 50 MiB), verifies MIME type + binary magic bytes (`ID3`/MPEG frame sync for MP3, `RIFF....WAVE` for WAV), uploads privately to S3, and removes the temporary file in `finally`.
5. `Recording.status` moves to `stored` and `storage_key` is saved **only after** storage upload succeeds.

---

## 3. Private S3 Storage & Least-Privilege IAM

Storage key convention:

- Matched branch calls: `recordings/{branch_id}/{call_id}.{ext}`
- Unmatched inbound calls (`branch_id = null`): `recordings/unassigned/{call_id}.{ext}`

Generate the least-privilege IAM policy template scoped strictly to your bucket:

```bash
./scripts/setup-aws.sh --iam-template
```

When ready for AWS setup (requires explicit billable confirmation):

```bash
./scripts/setup-aws.sh --check
./scripts/setup-aws.sh --configure-credentials
./scripts/setup-aws.sh --provision-bucket --confirm-billable
```

`--provision-bucket --confirm-billable` enables:
- S3 Public Access Block (all 4 public locks enabled)
- Default SSE-S3 (`AES256`) bucket encryption
- TLS-only (`Deny` when `aws:SecureTransport == false`) bucket policy

---

## 4. Admin-Only Playback Access & Security Caveats

- Endpoint (separate from employee OpenAPI contract): `GET /api/v1/admin/calls/{call}/recording`
- Protected by `auth:sanctum` and `RecordingPolicy`:
  - `super_admin` (active): allowed across branches (including unmatched `unassigned` recordings)
  - `branch_admin` (active): restricted strictly to recordings matching their own `branch_id`
  - `employee`, `team_leader`, cross-branch `branch_admin`, and inactive accounts: **HTTP 403 / 404 denied**
- Returns a **5-minute presigned S3 playback URL** (`RECORDINGS_URL_TTL_MINUTES=5`).
- Employee-facing `CallResource` (`GET /api/v1/calls*`) never exposes `storage_key`, `provider_recording_id`, or `playback_url`.
- Firebase push notifications and Reverb WebSocket payloads never contain recording metadata or URLs.

> **Security Note:** Presigned S3 URLs grant read access to anyone holding the URL until expiry (`expires_at`). Treat playback URLs as short-lived credentials: never log them, cache them in shared proxies, or forward them to unauthorized users. Authorized requests are audit-logged by user ID, role, call ID, recording ID, and expiration timestamp (never the signed URL itself).

---

## 5. Privacy, Consent Notice & Retention Policy

- **Notice & Consent Responsibility**: Before setting `PLIVO_RECORDING_CONSENT_CONFIRMED=true`, organizations must configure appropriate caller/employee call-recording disclosures and comply with applicable telecom/privacy laws.
- **Retention**: No fixed statutory period is hardcoded (`RECORDINGS_RETENTION_DAYS` defaults to blank). When your organization defines `RECORDINGS_RETENTION_DAYS=<N>`, run:

```bash
docker compose exec app php artisan recordings:purge-expired --dry-run
docker compose exec app php artisan recordings:purge-expired
```

Objects are deleted from S3 before removing their metadata rows. Never commit real customer audio recordings to Git.

---

## 6. Offline Verification Commands

```bash
./scripts/setup-aws.sh --preflight
./scripts/setup-aws.sh --demo-recording
```
