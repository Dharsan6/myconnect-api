#!/usr/bin/env bash
# Outbound Plivo acceptance preflight & guided live test runner for MY CONNECT (B6/B7).
# Defaults to safe --preflight mode (zero real telephone calls placed).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/test-plivo-outbound-acceptance.sh [--preflight | --live --confirm-real-call]

Modes:
  --preflight                 Run Docker, V3 signature middleware, worker, and Pest outbound telephony suite (default; zero real calls).
  --live --confirm-real-call  Interactive controlled PSTN test calling ONE authorized test number (requires PLIVO_LIVE_ENABLED=true).
EOF
}

run_preflight() {
  check_backend_prerequisites
  verify_public_exposure_safety

  local base_url
  base_url="$(get_env_value APP_URL)"
  base_url="${base_url:-http://localhost}"
  base_url="${base_url%/}"

  log_info "Verifying outbound Plivo routes enforce V3 HMAC rejection on unsigned requests..."
  for route in answer ring hangup dial-callback dial-action; do
    local code
    code="$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' -X POST "${base_url}/webhooks/plivo/outbound/${route}")"
    if [[ "$code" != "403" ]]; then
      log_err "Expected 403 for unsigned POST /webhooks/plivo/outbound/${route}, got ${code}."
      exit 1
    fi
  done
  log_ok "All 5 outbound webhook routes reject unsigned callbacks with HTTP 403."

  log_info "Running B6/B7 outbound telephony regression tests (isolated fake Plivo provider)..."
  docker_compose_artisan test \
    tests/Feature/Telephony/LivePlivoClientAndInitiationTest.php \
    tests/Feature/Telephony/PlivoWebhookSignatureAndAnswerTest.php \
    tests/Feature/Telephony/PlivoWebhookLifecycleTest.php \
    tests/Feature/Telephony/PlivoTelephonySafeguardsTest.php

  log_info "Checking live outbound Plivo config readiness..."
  if docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config >/dev/null 2>&1; then
    log_ok "Local .env Plivo outbound configuration looks complete (use --live --confirm-real-call when ready)."
  else
    log_warn "Live Plivo credentials/HTTPS URL are not yet complete (safe to keep PLIVO_LIVE_ENABLED=false)."
  fi
}

run_live() {
  local confirm="${1:-}"
  if [[ "$confirm" != "--confirm-real-call" ]]; then
    log_err "Refusing to place a live outbound call without '--confirm-real-call'."
    exit 1
  fi
  if [[ ! -t 0 ]]; then
    log_err "Interactive TTY required for live PSTN acceptance test."
    exit 1
  fi

  check_backend_prerequisites
  verify_public_exposure_safety
  docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config

  local live_flag
  live_flag="$(printf '%s' "$(get_env_value PLIVO_LIVE_ENABLED)" | tr '[:upper:]' '[:lower:]')"
  if [[ "$live_flag" != "true" && "$live_flag" != "1" ]]; then
    log_err "PLIVO_LIVE_ENABLED is not true. Authorize with: scripts/setup-plivo.sh --enable-live --confirm"
    exit 1
  fi

  local base_url access_token target_phone client_req_id
  base_url="$(get_env_value PLIVO_WEBHOOK_BASE_URL)"
  base_url="${base_url:-$(get_env_value APP_URL)}"
  base_url="${base_url%/}"

  printf 'Enter Sanctum bearer token for the test employee (hidden): '
  read -r -s access_token
  printf '\n'
  printf 'Enter Plivo-verified destination E.164 phone number (+91...): '
  read -r target_phone
  if ! validate_e164 "$target_phone"; then
    log_err "Invalid E.164 phone number."
    exit 1
  fi

  printf 'Confirm placing ONE live call to %s via %s [y/N]: ' "$(mask_phone "$target_phone")" "$base_url"
  read -r reply
  if [[ "$reply" != "y" && "$reply" != "Y" ]]; then
    log_info "Live call cancelled by user."
    exit 0
  fi

  client_req_id="$(python3 -c 'import uuid; print(uuid.uuid4())')"
  local response http_code body call_id
  response="$(curl -sS -w '\n%{http_code}' -X POST "${base_url}/api/v1/calls" \
    -H 'Accept: application/json' \
    -H 'Content-Type: application/json' \
    -H "Authorization: Bearer ${access_token}" \
    -H 'ngrok-skip-browser-warning: true' \
    -d "{\"phone\":\"${target_phone}\",\"client_request_id\":\"${client_req_id}\"}")"
  http_code="$(printf '%s' "$response" | tail -n1)"
  body="$(printf '%s' "$response" | sed '$d')"

  if [[ "$http_code" != "201" ]]; then
    log_err "Call reservation failed with HTTP ${http_code}: ${body}"
    exit 1
  fi

  call_id="$(printf '%s' "$body" | jq -r '.id')"
  log_ok "Reserved live outbound Call ID=${call_id}. Answer your employee phone first, then customer phone, speak briefly, and hang up."

  local poll=0 status="reserved"
  while [[ $poll -lt 36 ]]; do
    sleep 5
    local call_json
    call_json="$(curl -sS -H 'Accept: application/json' -H "Authorization: Bearer ${access_token}" -H 'ngrok-skip-browser-warning: true' "${base_url}/api/v1/calls/${call_id}")"
    status="$(printf '%s' "$call_json" | jq -r '.status // "unknown"')"
    local disp_req dur
    disp_req="$(printf '%s' "$call_json" | jq -r '.disposition_required')"
    dur="$(printf '%s' "$call_json" | jq -r '.duration_seconds // 0')"
    log_info "Poll $((poll + 1)): status=${status}, disposition_required=${disp_req}, duration=${dur}s"
    if [[ "$status" == "ended" || "$status" == "busy" || "$status" == "unanswered" || "$status" == "failed" ]]; then
      break
    fi
    poll=$((poll + 1))
  done

  unset access_token
  log_ok "Completed live outbound observation (call_id=${call_id}, final_status=${status}). Remember to run 'scripts/setup-plivo.sh --disable-live' when done."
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
