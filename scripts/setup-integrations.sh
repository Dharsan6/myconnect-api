#!/usr/bin/env bash
# Single guided entry point for MY CONNECT local & external cloud integrations.
# Safe to rerun; keeps PLIVO_LIVE_ENABLED=false and creates no billable cloud resources unless explicitly requested.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/setup-integrations.sh [MODE]

Modes:
  --check        Verify local tools, Docker stack, B7 safety, ngrok/Plivo/Firebase/AWS readiness without touching cloud resources (default).
  --b7-demo      Run automated B7 Postman cross-client blocking proof end-to-end (isolated synthetic data, auto-cleaned).
  --preflight    Run offline/local security & telephony preflight checks (B6 outbound + B8 inbound).
  --interactive  Guided walkthrough prompting only for missing local/cloud steps (ngrok token, Plivo credentials, Voice App sync).
  --all-safe     Execute --check + --b7-demo + --preflight safely with zero billable or PSTN side effects.
  --help         Show this help text.
EOF
}

run_check() {
  log_info "=== [1/5] Detecting MacBook & container tools ==="
  local tools=("docker" "git" "node" "npm" "aws" "jq" "python3" "curl" "ngrok")
  for t in "${tools[@]}"; do
    if command -v "$t" >/dev/null 2>&1; then
      log_ok "Tool available: ${t} ($(command -v "$t"))"
    else
      log_warn "Tool missing: ${t}"
    fi
  done

  log_info "=== [2/5] Verifying Docker services, Redis, and Health Endpoint ==="
  check_backend_prerequisites
  verify_public_exposure_safety

  log_info "=== [3/5] Checking ngrok configuration & safety ==="
  "${SCRIPT_DIR}/ngrok-tunnel.sh" --check-only || true

  log_info "=== [4/5] Checking Plivo configuration readiness (PLIVO_LIVE_ENABLED=false safe) ==="
  docker_compose_app_php scripts/configure-plivo-voice-app.php --check-local-config || true

  log_info "=== [5/6] Checking Laravel Reverb WebSocket readiness ==="
  "${SCRIPT_DIR}/setup-reverb.sh" --check || true

  log_info "=== [6/6] Checking upcoming B11 (AWS S3) & B9 Firebase readiness ==="
  "${SCRIPT_DIR}/setup-firebase.sh" --check || true
  "${SCRIPT_DIR}/setup-aws.sh" --check || true

  log_ok "Integration status check completed safely."
}

run_preflight() {
  log_info "Running Outbound (B6/B7), Inbound (B8), Firebase Push (B9), Reverb WebSocket (B10) & Recordings (B11) offline preflight checks..."
  "${SCRIPT_DIR}/test-plivo-outbound-acceptance.sh" --preflight
  "${SCRIPT_DIR}/test-plivo-inbound-acceptance.sh" --preflight
  "${SCRIPT_DIR}/setup-firebase.sh" --preflight
  "${SCRIPT_DIR}/setup-reverb.sh" --preflight
  "${SCRIPT_DIR}/setup-aws.sh" --preflight
  log_ok "All offline telephony, push, realtime & recordings preflight checks passed."
}

run_b7_demo() {
  log_info "Running automated B7 Postman collection proof via Node v26..."
  node "${SCRIPT_DIR}/run-b7-demo.mjs"
}

run_interactive() {
  if [[ ! -t 0 ]]; then
    log_err "--interactive requires a terminal TTY."
    exit 1
  fi

  run_check

  local reply
  printf '\nRun automated B7 Postman demo now? [Y/n]: '
  read -r reply
  if [[ "$reply" != "n" && "$reply" != "N" ]]; then
    run_b7_demo
  fi

  if ! "${SCRIPT_DIR}/ngrok-tunnel.sh" --check-only >/dev/null 2>&1; then
    printf '\nConfigure ngrok authtoken now? [y/N]: '
    read -r reply
    if [[ "$reply" == "y" || "$reply" == "Y" ]]; then
      "${SCRIPT_DIR}/ngrok-tunnel.sh" --configure-auth
    fi
  fi

  printf '\nEnter/update Plivo credentials in .env now? [y/N]: '
  read -r reply
  if [[ "$reply" == "y" || "$reply" == "Y" ]]; then
    "${SCRIPT_DIR}/setup-plivo.sh" --configure
  fi

  printf '\nStart ngrok HTTPS tunnel (safely verifying internal demo routes are off) and sync Plivo Inbound Voice App? [y/N]: '
  read -r reply
  if [[ "$reply" == "y" || "$reply" == "Y" ]]; then
    "${SCRIPT_DIR}/ngrok-tunnel.sh" --start
    "${SCRIPT_DIR}/setup-plivo.sh" --sync-voice-app
  fi

  log_ok "Guided setup finished. Run 'scripts/test-plivo-outbound-acceptance.sh --live --confirm-real-call' or '--inbound' only when authorized."
}

main() {
  local mode="${1:---check}"
  case "$mode" in
    --check)
      run_check
      ;;
    --b7-demo)
      run_b7_demo
      ;;
    --reverb-demo)
      "${SCRIPT_DIR}/setup-reverb.sh" --demo
      ;;
    --preflight)
      run_preflight
      ;;
    --all-safe)
      run_check
      run_b7_demo
      run_preflight
      "${SCRIPT_DIR}/setup-reverb.sh" --demo
      "${SCRIPT_DIR}/setup-aws.sh" --demo-recording
      ;;
    --interactive)
      run_interactive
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
