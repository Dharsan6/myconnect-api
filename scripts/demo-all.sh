#!/usr/bin/env bash
# Single-command MY CONNECT end-to-end automated demonstration runner (B15).
# Safely executes activation/login, CRM, outbound/inbound telephony webhooks, B7 blocking,
# simulated FCM push, real local Reverb WebSocket delivery, and synthetic B11 S3 recording access.
# Restores .env and leaves the development database untouched.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

main() {
  log_info "=== MY CONNECT Automated End-to-End Demo (B15) ==="
  check_backend_prerequisites
  verify_public_exposure_safety

  log_info "Executing core HTTP API + Plivo webhook + FCM push simulation flow..."
  docker_compose_app_php scripts/demo-end-to-end.php

  log_info "[10/12] Executing B7 live HTTP cross-client blocking proof..."
  node "${SCRIPT_DIR}/run-b7-demo.mjs"

  log_info "[11/12] Executing B10 real WebSocket private-channel & broadcast proof..."
  "${SCRIPT_DIR}/setup-reverb.sh" --demo

  log_info "[12/12] Executing B11 synthetic recording ingestion & admin playback proof..."
  "${SCRIPT_DIR}/setup-aws.sh" --demo-recording

  verify_public_exposure_safety
  log_ok "ALL 12 B15 automated demonstration stages passed cleanly!"
}

main "$@"
