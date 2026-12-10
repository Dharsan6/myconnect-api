#!/usr/bin/env bash
# Reusable Firebase Service Account validation & setup helper for MY CONNECT (upcoming B9 FCM milestone).
# Does NOT provision cloud resources or install kreait/laravel-firebase prematurely.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

DEFAULT_CONTAINER_CRED_PATH="/var/www/html/storage/app/private/firebase-credentials.json"
DEFAULT_HOST_CRED_PATH="${REPO_ROOT}/storage/app/private/firebase-credentials.json"

usage() {
  cat <<'EOF'
Usage: scripts/setup-firebase.sh [--check | --install-json <path-to-service-account.json>]

Options:
  --check             Validate .env FIREBASE_CREDENTIALS path, .gitignore coverage, and JSON structure (default; never prints private keys).
  --install-json SRC  Copy downloaded Firebase service account JSON safely into storage/app/private/firebase-credentials.json (chmod 600).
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
  local cred_path
  cred_path="$(get_env_value FIREBASE_CREDENTIALS)"
  cred_path="${cred_path:-$DEFAULT_CONTAINER_CRED_PATH}"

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
    log_warn "Firebase service account file not present yet at ${host_path} (required starting at B9)."
    log_info "To configure later: download JSON from Firebase Console -> Project Settings -> Service accounts, then run:"
    log_info "  scripts/setup-firebase.sh --install-json ~/Downloads/<your-firebase-adminsdk>.json"
    return 2
  fi

  validate_firebase_json_file "$host_path"
  log_ok "Container path ${cred_path} is mounted and ready for B9."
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
  docker_compose_artisan config:clear >/dev/null 2>&1 || true

  log_ok "Installed Firebase service account JSON safely to ${DEFAULT_HOST_CRED_PATH} (chmod 600) and updated .env."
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
