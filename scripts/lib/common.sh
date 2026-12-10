#!/usr/bin/env bash
# Shared helper functions for MY CONNECT automation and integration scripts.
# Never logs secrets, tokens, or unmasked phone numbers.

set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="${REPO_ROOT}/.env"

log_info() {
  printf '[INFO] %s\n' "$*"
}

log_ok() {
  printf '[OK]   %s\n' "$*"
}

log_warn() {
  printf '[WARN] %s\n' "$*" >&2
}

log_err() {
  printf '[ERR]  %s\n' "$*" >&2
}

require_cmd() {
  local cmd="$1"
  if ! command -v "$cmd" >/dev/null 2>&1; then
    log_err "Required command not found: ${cmd}"
    return 1
  fi
}

require_env_file() {
  if [[ ! -f "$ENV_FILE" ]]; then
    log_err ".env file not found at ${ENV_FILE}. Copy .env.example to .env first."
    return 1
  fi
}

get_env_value() {
  local key="$1"
  local file="${2:-$ENV_FILE}"
  python3 - "$file" "$key" <<'PY'
import sys, pathlib
p = pathlib.Path(sys.argv[1])
key = sys.argv[2]
if not p.exists():
    sys.exit(0)
for line in p.read_text(encoding='utf-8').splitlines():
    s = line.strip()
    if not s or s.startswith('#') or '=' not in s:
        continue
    k, v = line.split('=', 1)
    if k.strip() == key:
        v = v.strip()
        if (v.startswith('"') and v.endswith('"')) or (v.startswith("'") and v.endswith("'")):
            v = v[1:-1]
        print(v)
        sys.exit(0)
PY
}

upsert_env_value() {
  local key="$1"
  local value="$2"
  local file="${3:-$ENV_FILE}"
  python3 - "$file" "$key" "$value" <<'PY'
import sys, pathlib
p = pathlib.Path(sys.argv[1])
key = sys.argv[2]
value = sys.argv[3]
lines = p.read_text(encoding='utf-8').splitlines()
prefix = f"{key}="
replaced = False
out = []
for line in lines:
    if line.startswith(prefix):
        out.append(f"{key}={value}")
        replaced = True
    else:
        out.append(line)
if not replaced:
    out.append(f"{key}={value}")
p.write_text("\n".join(out) + "\n", encoding='utf-8')
PY
}

mask_phone() {
  local phone="$1"
  local len=${#phone}
  if [[ "$len" -lt 6 ]]; then
    printf '***'
    return
  fi
  printf '%s***%s' "${phone:0:5}" "${phone:len-3:3}"
}

validate_e164() {
  local phone="$1"
  [[ "$phone" =~ ^\+[1-9][0-9]{7,14}$ ]]
}

validate_https_url() {
  local url="$1"
  [[ "$url" =~ ^https://[A-Za-z0-9._-]+(:[0-9]+)?(/[^[:space:]]*)?$ ]]
}

docker_compose_app_php() {
  (cd "$REPO_ROOT" && docker compose exec -T app php "$@")
}

docker_compose_artisan() {
  (cd "$REPO_ROOT" && docker compose exec -T app php artisan "$@")
}

check_backend_prerequisites() {
  require_cmd docker
  require_cmd curl
  require_cmd jq
  require_cmd node
  require_cmd python3
  require_env_file

  log_info "Checking Docker Compose services..."
  local running_services
  running_services="$(cd "$REPO_ROOT" && docker compose ps --status running --services 2>/dev/null || true)"
  local required_services=("app" "nginx" "mysql" "redis" "worker" "reverb")
  for svc in "${required_services[@]}"; do
    if ! printf '%s\n' "$running_services" | grep -qx "$svc"; then
      log_err "Docker service '${svc}' is not running. Start stack with: docker compose up -d"
      return 1
    fi
  done
  log_ok "All 6 Docker services (app, nginx, mysql, redis, worker, reverb) are running."

  local redis_ping
  redis_ping="$(cd "$REPO_ROOT" && docker compose exec -T redis redis-cli ping 2>/dev/null | tr -d '\r' || true)"
  if [[ "$redis_ping" != "PONG" ]]; then
    log_err "Redis health check failed (got '${redis_ping}')."
    return 1
  fi
  log_ok "Redis responded PONG."

  local base_url
  base_url="$(get_env_value APP_URL)"
  base_url="${base_url:-http://localhost}"
  base_url="${base_url%/}"

  local health_json
  health_json="$(curl --noproxy '*' -fsS "${base_url}/api/v1/health" 2>/dev/null || true)"
  if [[ "$(printf '%s' "$health_json" | jq -r '.status // empty' 2>/dev/null || true)" != "ok" ]]; then
    log_err "Backend health check failed at ${base_url}/api/v1/health (response: ${health_json})."
    return 1
  fi
  log_ok "Health endpoint ${base_url}/api/v1/health returned {\"status\":\"ok\"}."
}

verify_public_exposure_safety() {
  require_env_file
  local web_demo_env
  web_demo_env="$(printf '%s' "$(get_env_value MYCONNECT_WEB_DEMO_ENABLED)" | tr '[:upper:]' '[:lower:]')"
  if [[ "$web_demo_env" == "true" || "$web_demo_env" == "1" ]]; then
    log_err "Unsafe state: MYCONNECT_WEB_DEMO_ENABLED is enabled in .env. Refusing public tunnel exposure."
    return 1
  fi

  local web_demo_runtime
  web_demo_runtime="$(docker_compose_artisan tinker --execute='echo json_encode(config("myconnect.web_demo_enabled"));' | tr -d '\r\n')"
  if [[ "$web_demo_runtime" != "false" ]]; then
    log_err "Unsafe state: config('myconnect.web_demo_enabled') resolved to '${web_demo_runtime}'. Run 'php artisan config:clear' and keep MYCONNECT_WEB_DEMO_ENABLED=false."
    return 1
  fi
  log_ok "Internal demonstration route /internal/web/calls is disabled (config=false)."

  local base_url
  base_url="$(get_env_value APP_URL)"
  base_url="${base_url:-http://localhost}"
  base_url="${base_url%/}"

  local out_code in_code
  out_code="$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -X POST "${base_url}/webhooks/plivo/outbound/answer")"
  in_code="$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -X POST "${base_url}/webhooks/plivo/inbound/answer")"
  if [[ "$out_code" != "403" || "$in_code" != "403" ]]; then
    log_err "Webhook security check failed: unsigned outbound=${out_code}, inbound=${in_code} (expected 403 on both)."
    return 1
  fi
  log_ok "Plivo V3 signature middleware rejects unsigned requests (HTTP 403 on outbound & inbound webhooks)."
}
