# MY CONNECT — B13: AWS Mumbai (`ap-south-1`) Staging & Production Deployment Guide

## 1. Architecture Summary

- **Region**: AWS Asia Pacific (Mumbai) — `ap-south-1`
- **Public Ports (Security Group Inbound)**:
  - `80/tcp` (ACME HTTP-01 + HTTP->HTTPS redirect)
  - `443/tcp` (HTTPS REST API + WSS `/app/*` WebSocket reverse proxy)
  - `22/tcp` (**restricted strictly to your administrator static IP CIDR** — never `0.0.0.0/0`)
  - **MySQL (`3306`) and Redis (`6379`) are internal Docker bridge services only and must NEVER be exposed publicly.**
- **Containers (`docker-compose.prod.yml`)**: `nginx` -> `app` (PHP-FPM 8.3), `reverb`, `worker`, `scheduler`, `mysql` 8.0, `redis` 7.
  - Managed upgrade path: replace containerized `mysql` / `redis` with AWS RDS MySQL 8 (Multi-AZ) and Amazon ElastiCache Redis in the same VPC subnet without application changes.

---

## 2. Step-by-Step Provisioning Checklist (When Ready for Cloud Launch)

1. **Launch EC2 (`t3.small` or larger, Ubuntu 24.04) in `ap-south-1`** and attach Security Group (`80`, `443` public; `22` admin IP only).
2. **Install Docker Engine + Docker Compose v2 + AWS CLI** on the instance and clone the repo.
3. **DNS**: Point your domain (e.g. `api.your-domain.example`) `A` record to the EC2 Elastic IP.
4. **Configure Environment**:
   ```bash
   cp .env.production.example .env
   # Set APP_KEY (`php artisan key:generate`), DB passwords, REVERB secrets, API_DOMAIN, AWS credentials
   docker compose exec app php scripts/validate-prod-env.php .env
   ```
5. **Provision Private S3 Buckets (`ap-south-1`, Block Public Access + SSE-S3 AES256)**:
   - Recordings bucket: `./scripts/setup-aws.sh --provision-bucket --confirm-billable`
   - Nightly DB backup bucket (`AWS_BACKUPS_BUCKET=myconnect-backups-private`) with matching Block Public Access & encryption.
6. **Issue Let's Encrypt TLS Certificate & Deploy**:
   ```bash
   ./scripts/setup-tls.sh --issue api.your-domain.example you@example.com
   ./scripts/deploy-prod.sh --deploy
   ```
7. **Verify Public HTTPS & WSS**:
   ```bash
   curl -fsS https://api.your-domain.example/api/v1/health
   # Expected: {"status":"ok"}
   ```

---

## 3. Automated Nightly Backups (`cron`)

Add a root/deploy crontab entry on the EC2 host:

```cron
15 2 * * * /home/ubuntu/myconnect-api/scripts/backup-db-s3.sh --upload >> /var/log/myconnect-backup.log 2>&1
0 3 * * 0 /home/ubuntu/myconnect-api/scripts/setup-tls.sh --renew >> /var/log/myconnect-tls.log 2>&1
```

Test backups safely locally without uploading:
```bash
./scripts/backup-db-s3.sh --dry-run
```

Restore is deliberately guarded because it replaces the configured database. First take and verify a current backup, then select one exact key (never a wildcard):

```bash
./scripts/restore-db-s3.sh --from-s3 db/myconnect-YYYYMMDDTHHMMSSZ.sql.gz --confirm-restore
docker compose -f docker-compose.prod.yml exec -T app php artisan migrate --force
curl -fsS https://api.your-domain.example/api/v1/health
```

---

## 4. Exact Plivo Console Webhook URLs (Production HTTPS)

Once TLS is active, sync automatically with `./scripts/setup-plivo.sh --sync-voice-app` or enter:

- **Outbound callbacks** (sent dynamically per call using `PLIVO_WEBHOOK_BASE_URL`):
  - `POST https://<domain>/webhooks/plivo/outbound/answer`
  - `POST https://<domain>/webhooks/plivo/outbound/ring`
  - `POST https://<domain>/webhooks/plivo/outbound/dial-callback`
  - `POST https://<domain>/webhooks/plivo/outbound/dial-action`
  - `POST https://<domain>/webhooks/plivo/outbound/hangup`
  - `POST https://<domain>/webhooks/plivo/recording` (used only when recording + consent are enabled)
- **Inbound Voice Application** (configure once in Plivo Console / sync script):
  - **Primary Answer URL (`POST`)**: `https://<domain>/webhooks/plivo/inbound/answer`
  - **Hangup URL (`POST`)**: `https://<domain>/webhooks/plivo/inbound/hangup`
