#!/usr/bin/env bash
# Inbound Plivo acceptance preflight & guided live test runner for MY CONNECT (B8).
# Defaults to safe --preflight mode (zero real telephone calls placed).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/test-plivo-inbound-acceptance.sh [--preflight | --live --confirm-real-call]

Modes:
  --preflight                 Run Docker, inbound V3 signature middleware, worker, and Pest inbound IVR/CRM suite (default; zero real calls).
  --live --confirm-real-call  Verify Plivo Inbound Voice App URLs & observe a live test call dialed by you to PLIVO_INBOUND_NUMBER.
EOF
}

run_preflight() {
  check_backend_prerequisites
  verify_public_exposure_safety

  local base_url
  base_url="$(get_env_value APP_URL)"
  base_url="${base_url:-http://localhost}"
  base_url="${base_url%/}"

  log_info "Verifying inbound Plivo routes enforce V3 HMAC rejection on unsigned requests..."
  for route in answer extension dial-result dial-callback hangup; do
    local code
    code="$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -X POST "${base_url}/webhooks/plivo/inbound/${route}")"
    if [[ "$code" != "403" ]]; then
      log_err "Expected 403 for unsigned POST /webhooks/plivo/inbound/${route}, got ${code}."
      exit 1
    fi
  done
  log_ok "All 5 inbound webhook routes reject unsigned callbacks with HTTP 403."

  log_info "Running B8 inbound IVR, routing, and CRM lifecycle regression tests..."
  docker_compose_artisan test \
    tests/Feature/Telephony/PlivoInboundIvrAndRoutingTest.php \
    tests/Feature/Telephony/PlivoInboundLifecycleAndCrmTest.php

  log_info "Checking live inbound Plivo config readiness..."
  if docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config >/dev/null 2>&1; then
    log_ok "Local .env Plivo inbound configuration looks complete."
  else
    log_warn "Live Plivo credentials/HTTPS URL are not yet complete (safe to keep PLIVO_LIVE_ENABLED=false)."
  fi
}

run_live() {
  local confirm="${1:-}"
  if [[ "$confirm" != "--confirm-real-call" ]]; then
    log_err "Refusing to start live inbound acceptance without '--confirm-real-call'."
    exit 1
  fi
  if [[ ! -t 0 ]]; then
    log_err "Interactive TTY required for live inbound PSTN acceptance test."
    exit 1
  fi

  check_backend_prerequisites
  verify_public_exposure_safety
  docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config
  docker_compose_app_php scripts/configure-plivo-voice-app.php --verify-only

  local inbound_num base_url
  inbound_num="$(get_env_value PLIVO_INBOUND_NUMBER)"
  base_url="$(get_env_value PLIVO_WEBHOOK_BASE_URL)"
  log_info "Ready to observe live inbound call on $(mask_phone "$inbound_num") via ${base_url}."
  log_info "1. Set your test employee (e.g. extension 101) to 'available'."
  log_info "2. Dial $(mask_phone "$inbound_num") from a test customer phone and enter extension 101."
  printf 'Press Enter once you start the test call (will watch latest inbound call for 90s)... '
  read -r _

  local poll=0
  while [[ $poll -lt 18 ]]; do
    sleep 5
    docker_compose_artisan tinker --execute='
      $call = \App\Models\Call::withoutGlobalScopes()->where("direction","inbound")->latest("id")->first();
      echo $call ? json_encode(["id"=>$call->id,"status"=>$call->status?->value,"employee_id"=>$call->employee_id,"disposition_required"=>$call->disposition_required,"answered_at"=>$call->answered_at,"ended_at"=>$call->ended_at]) : "waiting";
    '
    printf '\n'
    poll=$((poll + 1))
  done
}

main() {
  local mode="${1:---preflight}"
  case "$mode" in
    --preflight)
      run_preflight
      ;;
    --live)
      run_live "${2:-}"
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
