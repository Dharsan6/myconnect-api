#!/usr/bin/env bash
# Safe ngrok configuration & tunnel startup helper for MY CONNECT Plivo webhooks.
# Enforces security pre-flight checks BEFORE exposing localhost port 80.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

NGROK_PID_FILE="${REPO_ROOT}/storage/logs/ngrok-tunnel.pid"
NGROK_LOG_FILE="${REPO_ROOT}/storage/logs/ngrok-tunnel.log"

usage() {
  cat <<'EOF'
Usage: scripts/ngrok-tunnel.sh [--check-only | --configure-auth | --start | --stop | --status]

Options:
  --check-only      Verify ngrok installation, authtoken config, and backend safety without opening a tunnel.
  --configure-auth  Securely prompt for ngrok authtoken (hidden input) and store it via `ngrok config add-authtoken`.
  --start           Run backend safety checks, start `ngrok http <APP_PORT>`, wait for HTTPS URL, and update PLIVO_WEBHOOK_BASE_URL in .env.
  --stop            Stop background ngrok tunnel started by this script.
  --status          Show current ngrok tunnel status (masking nothing sensitive).
EOF
}

check_ngrok_auth_configured() {
  local cfg_path
  cfg_path="$(ngrok config check 2>&1 || true)"
  if [[ "$cfg_path" != *"Valid configuration file at "* ]]; then
    log_warn "ngrok config check did not find a valid config file yet: ${cfg_path}"
    return 1
  fi
  local yaml_file
  yaml_file="${cfg_path##*Valid configuration file at }"
  yaml_file="$(printf '%s' "$yaml_file" | tr -d '\r\n')"
  if [[ ! -f "$yaml_file" ]] || ! grep -qE '^[[:space:]]*authtoken:[[:space:]]*[^[:space:]]+' "$yaml_file"; then
    log_warn "ngrok authtoken is not yet configured in ${yaml_file}."
    return 1
  fi
  log_ok "ngrok configuration verified at ${yaml_file} (authtoken configured)."
  return 0
}

configure_auth() {
  require_cmd ngrok
  local token="${NGROK_AUTHTOKEN:-}"
  if [[ -z "$token" ]]; then
    if [[ ! -t 0 ]]; then
      log_err "Cannot prompt for ngrok authtoken in non-interactive mode. Set NGROK_AUTHTOKEN or run interactively."
      exit 1
    fi
    printf 'Enter your ngrok authtoken (input hidden; copy from https://dashboard.ngrok.com/get-started/your-authtoken): '
    read -r -s token
    printf '\n'
  fi
  if [[ -z "$token" ]]; then
    log_err "Empty ngrok authtoken supplied."
    exit 1
  fi
  ngrok config add-authtoken "$token" >/dev/null
  unset token
  check_ngrok_auth_configured
}

stop_tunnel() {
  if [[ -f "$NGROK_PID_FILE" ]]; then
    local pid
    pid="$(cat "$NGROK_PID_FILE" 2>/dev/null || true)"
    if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
      kill "$pid" 2>/dev/null || true
      sleep 1
      log_ok "Stopped ngrok tunnel (PID ${pid})."
    fi
    rm -f "$NGROK_PID_FILE"
  else
    log_info "No script-managed ngrok PID file found."
  fi
}

show_status() {
  local api_json
  api_json="$(curl --noproxy '*' -fsS http://127.0.0.1:4040/api/tunnels 2>/dev/null || true)"
  if [[ -z "$api_json" ]]; then
    log_info "No active ngrok local inspector found on 127.0.0.1:4040."
    return 1
  fi
  local https_url
  https_url="$(printf '%s' "$api_json" | jq -r '.tunnels[]? | select(.proto=="https") | .public_url' | head -n 1)"
  if [[ -z "$https_url" ]]; then
    log_warn "ngrok is running but no HTTPS tunnel was found."
    return 1
  fi
  log_ok "Active ngrok HTTPS tunnel: ${https_url}"
}

start_tunnel() {
  require_cmd ngrok
  check_backend_prerequisites
  verify_public_exposure_safety

  if ! check_ngrok_auth_configured; then
    log_err "Run 'scripts/ngrok-tunnel.sh --configure-auth' after obtaining your free authtoken at https://dashboard.ngrok.com/get-started/your-authtoken"
    exit 1
  fi

  local port
  port="$(get_env_value APP_PORT)"
  port="${port:-80}"

  if curl --noproxy '*' -fsS http://127.0.0.1:4040/api/tunnels >/dev/null 2>&1; then
    log_info "Reusing already-running ngrok tunnel..."
  else
    mkdir -p "$(dirname "$NGROK_PID_FILE")"
    log_info "Starting ngrok HTTPS tunnel forwarding to 127.0.0.1:${port}..."
    nohup ngrok http "$port" --log=stdout >"$NGROK_LOG_FILE" 2>&1 &
    local pid=$!
    printf '%s\n' "$pid" >"$NGROK_PID_FILE"

    local attempts=0
    while [[ $attempts -lt 20 ]]; do
      if curl --noproxy '*' -fsS http://127.0.0.1:4040/api/tunnels >/dev/null 2>&1; then
        break
      fi
      sleep 1
      attempts=$((attempts + 1))
    done
  fi

  local https_url
  https_url="$(curl --noproxy '*' -fsS http://127.0.0.1:4040/api/tunnels | jq -r '.tunnels[]? | select(.proto=="https") | .public_url' | head -n 1)"
  if ! validate_https_url "$https_url"; then
    log_err "Failed to obtain valid HTTPS tunnel URL from ngrok."
    exit 1
  fi

  upsert_env_value PLIVO_WEBHOOK_BASE_URL "${https_url%/}"
  docker_compose_artisan config:clear >/dev/null
  (cd "$REPO_ROOT" && docker compose restart worker >/dev/null)
  log_ok "Updated PLIVO_WEBHOOK_BASE_URL=${https_url%/} in .env and refreshed config/worker."

  local remote_health remote_webhook
  remote_health="$(curl -fsS -H 'ngrok-skip-browser-warning: true' "${https_url%/}/api/v1/health" 2>/dev/null || true)"
  remote_webhook="$(curl -sS -o /dev/null -w '%{http_code}' -H 'ngrok-skip-browser-warning: true' -X POST "${https_url%/}/webhooks/plivo/outbound/answer" || true)"
  if [[ "$(printf '%s' "$remote_health" | jq -r '.status // empty' 2>/dev/null || true)" != "ok" ]]; then
    log_warn "Public health check via ngrok did not return {\"status\":\"ok\"} yet (got: ${remote_health})."
  else
    log_ok "Public HTTPS health verified: ${https_url%/}/api/v1/health -> {\"status\":\"ok\"}"
  fi
  if [[ "$remote_webhook" == "403" ]]; then
    log_ok "Public unsigned webhook returns HTTP 403 (Plivo V3 protection intact)."
  else
    log_warn "Public unsigned webhook returned HTTP ${remote_webhook} (expected 403)."
  fi
}

main() {
  local mode="${1:---check-only}"
  case "$mode" in
    --check-only)
      require_cmd ngrok
      check_backend_prerequisites
      verify_public_exposure_safety
      check_ngrok_auth_configured || log_warn "Action needed: run 'scripts/ngrok-tunnel.sh --configure-auth' before starting a tunnel."
      ;;
    --configure-auth)
      configure_auth
      ;;
    --start)
      start_tunnel
      ;;
    --stop)
      stop_tunnel
      ;;
    --status)
      show_status
      ;;
    --help|-h)
      usage
      ;;
    *)
      usage
      exit 1
      ;;
  esac
}

main "$@"
