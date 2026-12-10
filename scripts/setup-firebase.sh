#!/usr/bin/env bash
# Reusable Firebase Service Account validation, setup & push preflight helper for MY CONNECT (B9).
# Keeps FIREBASE_LIVE_ENABLED=false by default and never commits service-account JSON credentials.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

DEFAULT_CONTAINER_CRED_PATH="/var/www/html/storage/app/private/firebase-credentials.json"
DEFAULT_HOST_CRED_PATH="${REPO_ROOT}/storage/app/private/firebase-credentials.json"

usage() {
  cat <<'EOF'
Usage: scripts/setup-firebase.sh [--check | --install-json <path> | --preflight | --demo-fake | --enable-live --confirm | --disable-live]

Options:
  --check                   Validate .env FIREBASE_CREDENTIALS path, FIREBASE_LIVE_ENABLED, .gitignore coverage, and JSON structure (default).
  --install-json SRC        Copy downloaded Firebase service account JSON safely into storage/app/private/firebase-credentials.json (chmod 600).
  --preflight               Run B9 push notification & scheduler Pest tests using fake Firebase services (zero live pushes).
  --demo-fake               Run a safe simulated `php artisan push:test` demonstration using isolated B7 synthetic records and clean up.
  --enable-live --confirm   Enable FIREBASE_LIVE_ENABLED=true only after credentials JSON and queue worker are verified.
  --disable-live            Revert FIREBASE_LIVE_ENABLED=false and restart app/worker cleanly.
EOF
}

validate_firebase_json_file() {
  local json_path="$1"
  python3 - "$json_path" <<'PY'
import json, sys, pathlib
p = pathlib.Path(sys.argv[1])
data = json.loads(p.read_text(encoding='utf-8'))
required = ['type', 'project_id', 'private_key_id', 'private_key', 'client_email']
missing = [k for k in required if not data.get(k)]
if data.get('type') != 'service_account':
    print("Invalid credential type (expected 'service_account').", file=sys.stderr)
    sys.exit(1)
if missing:
    print(f"Missing required Firebase JSON fields: {', '.join(missing)}", file=sys.stderr)
    sys.exit(1)
print(f"[OK]   Valid Firebase service account JSON (project_id={data['project_id']}, client_email={data['client_email']}, private_key=***redacted***).")
PY
}

check_firebase() {
  require_env_file
  local cred_path live_flag
  cred_path="$(get_env_value FIREBASE_CREDENTIALS)"
  cred_path="${cred_path:-$DEFAULT_CONTAINER_CRED_PATH}"
  live_flag="$(printf '%s' "$(get_env_value FIREBASE_LIVE_ENABLED)" | tr '[:upper:]' '[:lower:]')"
  live_flag="${live_flag:-false}"

  log_info "Firebase local status: FIREBASE_LIVE_ENABLED=${live_flag}, FIREBASE_CREDENTIALS=${cred_path}"

  if docker_compose_app_php -r "exit(class_exists(\Kreait\Firebase\Factory::class) ? 0 : 1);" >/dev/null 2>&1; then
    log_ok "kreait/laravel-firebase (FCM HTTP v1 SDK) is installed."
  else
    log_warn "kreait/laravel-firebase is not detected in vendor autoload."
  fi

  if grep -qE '^\*firebase\*\.json$|^\*service-account\*\.json$' "${REPO_ROOT}/.gitignore" \
    && grep -qx '\*' "${REPO_ROOT}/storage/app/private/.gitignore"; then
    log_ok "Gitignore rules protect storage/app/private/ and *firebase*.json credentials."
  else
    log_warn "Verify .gitignore excludes Firebase JSON credentials before adding service account files."
  fi

  local host_path="$cred_path"
  if [[ "$cred_path" == /var/www/html/* ]]; then
    host_path="${REPO_ROOT}/${cred_path#/var/www/html/}"
  fi

  if [[ ! -f "$host_path" ]]; then
    log_warn "Firebase service account file not present yet at ${host_path}."
    log_info "To enable live FCM: download JSON from Firebase Console -> Project Settings -> Service accounts, then run:"
    log_info "  scripts/setup-firebase.sh --install-json ~/Downloads/<your-firebase-adminsdk>.json"
    return 2
  fi

  validate_firebase_json_file "$host_path"
  log_ok "Container path ${cred_path} is mounted and ready."
}

install_json() {
  local src="${1:-}"
  if [[ -z "$src" || ! -f "$src" ]]; then
    log_err "Source Firebase service account JSON not found: '${src}'"
    exit 1
  fi

  validate_firebase_json_file "$src"
  mkdir -p "$(dirname "$DEFAULT_HOST_CRED_PATH")"
  cp "$src" "$DEFAULT_HOST_CRED_PATH"
  chmod 600 "$DEFAULT_HOST_CRED_PATH"
  upsert_env_value FIREBASE_CREDENTIALS "$DEFAULT_CONTAINER_CRED_PATH"
  if [[ -z "$(get_env_value FIREBASE_LIVE_ENABLED)" ]]; then
    upsert_env_value FIREBASE_LIVE_ENABLED "false"
  fi
  docker_compose_artisan config:clear >/dev/null 2>&1 || true

  log_ok "Installed Firebase service account JSON safely to ${DEFAULT_HOST_CRED_PATH} (chmod 600) and updated .env (FIREBASE_LIVE_ENABLED remains false)."
}

run_preflight() {
  check_backend_prerequisites
  log_info "Running B9 Firebase notification & scheduler Pest tests (fake provider, zero live pushes)..."
  docker_compose_artisan test \
    tests/Feature/Notifications/PushNotificationDeliveryTest.php \
    tests/Feature/Notifications/PushReminderSchedulerTest.php
  log_ok "B9 notification preflight tests passed."
}

run_demo_fake() {
  check_backend_prerequisites
  log_info 'Running safe simulated push:test demonstration using isolated B7 synthetic records...'
  local seed_out emp_id call_id
  seed_out="$(docker_compose_artisan demo:b7-pending-call)"
  trap 'docker_compose_artisan demo:b7-pending-call --cleanup >/dev/null 2>&1 || true' EXIT

  emp_id="$(printf '%s\n' "$seed_out" | awk -F= '/^DEMO_EMPLOYEE_ID=/{print $2}' | tr -d '\r')"
  call_id="$(printf '%s\n' "$seed_out" | awk -F= '/^DEMO_PENDING_CALL_ID=/{print $2}' | tr -d '\r')"

  if [[ -z "$emp_id" || -z "$call_id" ]]; then
    log_err "Failed to parse DEMO_EMPLOYEE_ID / DEMO_PENDING_CALL_ID."
    exit 1
  fi

  docker_compose_artisan push:test "$emp_id" pending_outcome "$call_id"
  docker_compose_artisan demo:b7-pending-call --cleanup
  trap - EXIT
  log_ok "Simulated push:test demo succeeded cleanly and cleaned up synthetic records."
}

enable_live() {
  local confirm="${1:-}"
  if [[ "$confirm" != "--confirm" ]]; then
    log_err "Refusing to enable FIREBASE_LIVE_ENABLED without '--confirm'."
    exit 1
  fi

  check_backend_prerequisites
  check_firebase
  upsert_env_value FIREBASE_LIVE_ENABLED "true"
  docker_compose_artisan config:clear >/dev/null
  (cd "$REPO_ROOT" && docker compose restart app worker >/dev/null)
  log_ok "FIREBASE_LIVE_ENABLED=true active. Test on a registered device with 'php artisan push:test <userId> <type> <id> --live'."
}

disable_live() {
  require_env_file
  upsert_env_value FIREBASE_LIVE_ENABLED "false"
  docker_compose_artisan config:clear >/dev/null 2>&1 || true
  (cd "$REPO_ROOT" && docker compose restart app worker >/dev/null)
  log_ok "FIREBASE_LIVE_ENABLED safely reverted to false and app/worker restarted."
}

main() {
  local mode="${1:---check}"
  case "$mode" in
    --check)
      check_firebase
      ;;
    --install-json)
      install_json "${2:-}"
      ;;
    --preflight)
      run_preflight
      ;;
    --demo-fake)
      run_demo_fake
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
