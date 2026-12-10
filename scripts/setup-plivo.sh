#!/usr/bin/env bash
# Guided, secret-safe Plivo configuration & Voice App automation for MY CONNECT.
# Keeps PLIVO_LIVE_ENABLED=false unless explicitly enabled by --enable-live --confirm.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/setup-plivo.sh [--check | --configure | --verify | --sync-voice-app | --enable-live --confirm | --disable-live]

Options:
  --check            Check local .env Plivo readiness without making external network calls (default).
  --configure        Securely prompt for Plivo Auth ID, Auth Token (hidden), DIDs, and optional HTTPS base URL, then validate.
  --verify           Validate existing .env Plivo credentials & DIDs read-only against Plivo API.
  --sync-voice-app   Idempotently create/update "MY CONNECT Inbound" Voice App and attach PLIVO_INBOUND_NUMBER.
  --enable-live      Flip PLIVO_LIVE_ENABLED=true only after passing checks and explicit --confirm.
  --disable-live     Safely revert PLIVO_LIVE_ENABLED=false and restart worker/app config cache.
EOF
}

configure_credentials() {
  require_env_file
  if [[ ! -t 0 ]]; then
    log_err "Interactive TTY required for --configure so secrets stay out of shell history."
    exit 1
  fi

  log_info "Starting secret-safe Plivo credential setup (Auth Token input is hidden; values are never logged)."

  local auth_id auth_token inbound_num outbound_num webhook_url
  printf 'Plivo Auth ID (leave blank to keep existing): '
  read -r auth_id
  printf 'Plivo Auth Token (hidden, leave blank to keep existing): '
  read -r -s auth_token
  printf '\n'
  printf 'Plivo Inbound Number E.164 (e.g. +91XXXXXXXXXX, leave blank to keep existing): '
  read -r inbound_num
  printf 'Plivo Outbound Number E.164 (e.g. +91YYYYYYYYYY, leave blank to keep existing): '
  read -r outbound_num
  printf 'Public HTTPS Webhook Base URL (e.g. https://xxxx.ngrok-free.app, leave blank to keep existing): '
  read -r webhook_url

  if [[ -n "$auth_id" ]]; then
    upsert_env_value PLIVO_AUTH_ID "$auth_id"
  fi
  if [[ -n "$auth_token" ]]; then
    upsert_env_value PLIVO_AUTH_TOKEN "$auth_token"
  fi
  if [[ -n "$inbound_num" ]]; then
    if ! validate_e164 "$inbound_num"; then
      log_err "Invalid E.164 format for PLIVO_INBOUND_NUMBER."
      exit 1
    fi
    upsert_env_value PLIVO_INBOUND_NUMBER "$inbound_num"
  fi
  if [[ -n "$outbound_num" ]]; then
    if ! validate_e164 "$outbound_num"; then
      log_err "Invalid E.164 format for PLIVO_OUTBOUND_NUMBER."
      exit 1
    fi
    upsert_env_value PLIVO_OUTBOUND_NUMBER "$outbound_num"
  fi
  if [[ -n "$webhook_url" ]]; then
    webhook_url="${webhook_url%/}"
    if ! validate_https_url "$webhook_url"; then
      log_err "PLIVO_WEBHOOK_BASE_URL must start with https://"
      exit 1
    fi
    upsert_env_value PLIVO_WEBHOOK_BASE_URL "$webhook_url"
  fi

  # Safety default remains false until user explicitly authorizes live calls
  if [[ -z "$(get_env_value PLIVO_LIVE_ENABLED)" ]]; then
    upsert_env_value PLIVO_LIVE_ENABLED "false"
  fi

  unset auth_id auth_token
  docker_compose_artisan config:clear >/dev/null
  log_ok "Saved Plivo settings into untracked .env safely (PLIVO_LIVE_ENABLED remains false)."

  docker_compose_app_php scripts/configure-plivo-voice-app.php --verify-only || true
}

enable_live() {
  local confirm_flag="${1:-}"
  if [[ "$confirm_flag" != "--confirm" ]]; then
    log_err "Refusing to enable live Plivo telephony without explicit '--confirm'."
    exit 1
  fi

  check_backend_prerequisites
  verify_public_exposure_safety
  docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config
  docker_compose_app_php scripts/configure-plivo-voice-app.php --verify-only

  upsert_env_value PLIVO_LIVE_ENABLED "true"
  docker_compose_artisan config:clear >/dev/null
  (cd "$REPO_ROOT" && docker compose restart app worker >/dev/null)
  log_ok "PLIVO_LIVE_ENABLED=true active (remember to run --disable-live immediately after acceptance testing)."
}

disable_live() {
  require_env_file
  upsert_env_value PLIVO_LIVE_ENABLED "false"
  docker_compose_artisan config:clear >/dev/null
  (cd "$REPO_ROOT" && docker compose restart app worker >/dev/null)
  log_ok "PLIVO_LIVE_ENABLED safely reverted to false and app/worker restarted."
}

main() {
  local cmd="${1:---check}"
  case "$cmd" in
    --check)
      check_backend_prerequisites
      docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config
      ;;
    --configure)
      check_backend_prerequisites
      configure_credentials
      ;;
    --verify)
      check_backend_prerequisites
      docker_compose_app_php scripts/configure-plivo-voice-app.php --verify-only
      ;;
    --sync-voice-app)
      check_backend_prerequisites
      verify_public_exposure_safety
      docker_compose_app_php scripts/configure-plivo-voice-app.php --sync-voice-app
      ;;
    --enable-live)
      enable_live "${2:-}"
      ;;
    --disable-live)
      disable_live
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
