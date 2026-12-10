#!/usr/bin/env bash
# Let's Encrypt TLS certificate helper for MY CONNECT production (nginx + certbot webroot).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/setup-tls.sh [--issue <domain> <email> | --renew]

Options:
  --issue DOMAIN EMAIL   Issue initial Let's Encrypt certificate via ACME HTTP-01 webroot on docker-compose.prod.yml.
  --renew                Renew Let's Encrypt certificates and gracefully reload nginx.
EOF
}

issue_cert() {
  local domain="${1:-}"
  local email="${2:-}"
  if [[ -z "$domain" || -z "$email" ]]; then
    usage
    exit 1
  fi

  cd "$REPO_ROOT"
  log_info "Temporarily starting Nginx in HTTP ACME bootstrap mode for ${domain}..."
  local bootstrap_id
  bootstrap_id="$(docker compose -f docker-compose.prod.yml run --service-ports -d \
    -v "${REPO_ROOT}/docker/nginx/production-http-bootstrap.conf.template:/etc/nginx/templates/default.conf.template:ro" \
    nginx)"
  trap 'docker rm -f "'"$bootstrap_id"'" >/dev/null 2>&1 || true' RETURN

  docker run --rm \
    -v myconnect-api_certbot_www:/var/www/certbot \
    -v myconnect-api_certbot_conf:/etc/letsencrypt \
    certbot/certbot certonly --webroot \
    --webroot-path=/var/www/certbot \
    -d "$domain" --email "$email" --agree-tos --no-eff-email --non-interactive

  docker rm -f "$bootstrap_id" >/dev/null
  trap - RETURN
  log_ok "Issued TLS certificate for ${domain}. Bootstrap Nginx was stopped; now run './scripts/deploy-prod.sh --deploy'."
}

renew_cert() {
  cd "$REPO_ROOT"
  docker run --rm \
    -v myconnect-api_certbot_www:/var/www/certbot \
    -v myconnect-api_certbot_conf:/etc/letsencrypt \
    certbot/certbot renew --quiet
  docker compose -f docker-compose.prod.yml exec -T nginx nginx -s reload
  log_ok "Certificate renewal & Nginx reload complete."
}

case "${1:-}" in
  --issue)
    issue_cert "${2:-}" "${3:-}"
    ;;
  --renew)
    renew_cert
    ;;
  --help|-h)
    usage
    ;;
  *)
    usage
    exit 1
    ;;
esac
