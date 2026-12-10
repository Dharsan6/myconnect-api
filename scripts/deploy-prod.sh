#!/usr/bin/env bash
# Guided production deployment script for AWS EC2 / Lightsail (ap-south-1).
# Supports `--dry-run` (default) and `--deploy` for controlled execution.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

COMPOSE_FILE="${REPO_ROOT}/docker-compose.prod.yml"
MODE="${1:---dry-run}"

usage() {
  cat <<'EOF'
Usage: scripts/deploy-prod.sh [--dry-run | --deploy]

Options:
  --dry-run   Validate docker-compose.prod.yml, Nginx config syntax, and .env checks without mutating containers.
  --deploy    Pull latest fast-forward main, validate production .env, build/start stack, migrate --force, cache configs, restart workers, and verify health.
EOF
}

validate_prod_stack() {
  require_cmd docker
  if [[ ! -f "$COMPOSE_FILE" ]]; then
    log_err "Missing ${COMPOSE_FILE}."
    exit 1
  fi
  (cd "$REPO_ROOT" && docker compose -f docker-compose.prod.yml config -q)
  log_ok "docker-compose.prod.yml schema validated."

  if [[ -f "${REPO_ROOT}/.env.production.example" ]]; then
    (cd "$REPO_ROOT" && docker compose -f docker-compose.prod.yml run --rm --no-deps -T -e API_DOMAIN=api.example.com nginx /bin/sh -c "envsubst '\${API_DOMAIN}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf && sed -i -e 's/listen 443 ssl;/listen 8088;/' -e '/^[[:space:]]*ssl_/d' /etc/nginx/conf.d/default.conf && nginx -t >/dev/null")
    log_ok "Production Nginx template syntax validated without requiring a live TLS certificate."
  fi
}

deploy() {
  require_env_file
  docker_compose_app_php scripts/validate-prod-env.php .env

  cd "$REPO_ROOT"
  log_info "Pulling latest branch fast-forward..."
  git pull --ff-only

  log_info "Building & starting production containers..."
  docker compose -f docker-compose.prod.yml up -d --build

  log_info "Installing production Composer autoloader and running migrations..."
  docker compose -f docker-compose.prod.yml exec -T app composer install --no-dev --optimize-autoloader
  docker compose -f docker-compose.prod.yml exec -T app php artisan migrate --force
  docker compose -f docker-compose.prod.yml exec -T app php artisan config:cache
  docker compose -f docker-compose.prod.yml exec -T app php artisan route:cache
  docker compose -f docker-compose.prod.yml exec -T app php artisan view:cache

  log_info "Restarting queue workers & Reverb server..."
  docker compose -f docker-compose.prod.yml exec -T worker php artisan queue:restart
  docker compose -f docker-compose.prod.yml restart reverb scheduler

  local domain
  domain="$(get_env_value API_DOMAIN)"
  if [[ -n "$domain" && "$domain" != "localhost" ]]; then
    log_info "Checking HTTPS health at https://${domain}/api/v1/health..."
    curl -fsS "https://${domain}/api/v1/health" && printf '\n'
  fi

  log_ok "Production deploy finished."
}

case "$MODE" in
  --dry-run)
    validate_prod_stack
    log_ok "Production dry-run validation passed."
    ;;
  --deploy)
    deploy
    ;;
  --help|-h)
    usage
    ;;
  *)
    usage
    exit 1
    ;;
esac
