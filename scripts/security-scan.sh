#!/usr/bin/env bash
# Lightweight tracked-source secret scan for local/CI use. Never prints a matched value.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

cd "$REPO_ROOT"

if command -v gitleaks >/dev/null 2>&1; then
  log_info "Running gitleaks against tracked source with redaction enabled..."
  gitleaks detect --source . --no-git --redact --exit-code 1
  log_ok "No secrets detected by gitleaks."
  exit 0
fi

# The fallback catches common committed credential formats without inspecting ignored .env files.
if git grep -qI -E '(-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{35}|gh[pousr]_[A-Za-z0-9_]{20,})' -- .; then
  log_err "Possible credential detected in tracked source. Install gitleaks for a redacted report."
  exit 1
fi

log_ok "No common credentials detected in tracked source (gitleaks not installed; fallback scan used)."
