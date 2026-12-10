#!/usr/bin/env bash
# Reusable Laravel Reverb WebSocket configuration & local demonstration script (B10).
# Safe to rerun; cleans up synthetic records automatically.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/setup-reverb.sh [--check | --preflight | --demo]

Options:
  --check      Verify Reverb container, Redis broadcasting/queue config, and /broadcasting/auth Sanctum middleware (default).
  --preflight  Run B10 Reverb private channel auth & realtime broadcasting Pest tests.
  --demo       Run real end-to-end WebSocket subscription & event delivery demonstration via scripts/test-reverb.mjs.
EOF
}

check_reverb() {
  check_backend_prerequisites

  local bcast queue_conn app_id app_key app_secret reverb_host reverb_port reverb_scheme
  bcast="$(get_env_value BROADCAST_CONNECTION)"
  queue_conn="$(get_env_value QUEUE_CONNECTION)"
  app_id="$(get_env_value REVERB_APP_ID)"
  app_key="$(get_env_value REVERB_APP_KEY)"
  app_secret="$(get_env_value REVERB_APP_SECRET)"
  reverb_host="$(get_env_value REVERB_HOST)"
  reverb_port="$(get_env_value REVERB_PORT)"
  reverb_scheme="$(get_env_value REVERB_SCHEME)"

  if [[ "$bcast" != "reverb" ]]; then
    log_err "BROADCAST_CONNECTION must be 'reverb' in .env (found '${bcast}')."
    exit 1
  fi
  if [[ "$queue_conn" != "redis" ]]; then
    log_err "QUEUE_CONNECTION must be 'redis' in .env (found '${queue_conn}')."
    exit 1
  fi
  if [[ -z "$app_id" || -z "$app_key" || -z "$app_secret" ]]; then
    log_err "REVERB_APP_ID, REVERB_APP_KEY, and REVERB_APP_SECRET must all be set in .env."
    exit 1
  fi

  log_info "Reverb local config: host=${reverb_host}, port=${reverb_port}, scheme=${reverb_scheme}, app_id=${app_id}, key=${app_key}, secret=SET(len=${#app_secret})"

  local auth_mw
  auth_mw="$(docker_compose_artisan route:list --path=broadcasting -v)"
  if [[ "$auth_mw" != *"Authenticate:sanctum"* ]]; then
    log_err "/broadcasting/auth does not enforce auth:sanctum middleware."
    exit 1
  fi
  log_ok "/broadcasting/auth enforces auth:sanctum."

  local base_url
  base_url="$(get_env_value APP_URL)"
  base_url="${base_url:-http://localhost}"
  local unauth_code
  unauth_code="$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -X POST "${base_url%/}/broadcasting/auth" -H 'Accept: application/json')"
  if [[ "$unauth_code" != "401" ]]; then
    log_err "Unauthenticated POST /broadcasting/auth returned HTTP ${unauth_code} (expected 401)."
    exit 1
  fi
  log_ok "Unauthenticated /broadcasting/auth rejected with HTTP 401."
}

run_preflight() {
  check_reverb
  log_info "Running B10 Reverb channel authorization and realtime broadcast Pest tests..."
  docker_compose_artisan test \
    tests/Feature/Realtime/ReverbBroadcastAuthorizationTest.php \
    tests/Feature/Realtime/RealtimeEventsBroadcastingTest.php
  log_ok "B10 Reverb preflight tests passed."
}

run_demo() {
  check_reverb
  node "${SCRIPT_DIR}/test-reverb.mjs"
}

main() {
  local mode="${1:---check}"
  case "$mode" in
    --check)
      check_reverb
      ;;
    --preflight)
      run_preflight
      ;;
    --demo)
      run_demo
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
