#!/usr/bin/env bash
# Resets synthetic/demo state in under 10 seconds without destroying or dropping the dev DB.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

USER_ID="${1:-}"

require_env_file
check_backend_prerequisites

log_info "Cleaning up any leftover synthetic demo-prep data..."
docker_compose_artisan demo:prepare --cleanup || true

if [[ -n "$USER_ID" ]]; then
  log_info "Clearing active/pending calls for demo User #${USER_ID}..."
  docker_compose_artisan demo:reset-calls "$USER_ID" --delete-synthetic
fi

log_info "Re-seeding or verifying demo workspace baseline and clearing caches..."
docker_compose_artisan optimize:clear >/dev/null
docker_compose_artisan queue:restart >/dev/null

log_ok "Demo reset complete cleanly."
