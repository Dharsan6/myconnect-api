#!/usr/bin/env bash
# Creates a gzipped MySQL 8 logical dump and optionally uploads it to a private S3 bucket (SSE-S3 AES256).
# Never logs DB passwords or AWS keys; leaves zero unencrypted SQL files behind.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

MODE="${1:---dry-run}"
COMPOSE_FILE="${COMPOSE_FILE:-${REPO_ROOT}/docker-compose.prod.yml}"

usage() {
  cat <<'EOF'
Usage: scripts/backup-db-s3.sh [--dry-run | --upload]

Options:
  --dry-run   Verify configuration and dump target database locally to a temp .sql.gz then remove it safely (no AWS calls).
  --upload    Dump database and upload encrypted with AES256 to s3://${AWS_BACKUPS_BUCKET}/db/ (requires AWS credentials & bucket).
EOF
}

run_backup() {
  local upload="${1:-false}"
  require_env_file
  require_cmd docker

  local db_name db_user db_pass region bucket timestamp tmp_dir dump_file s3_key
  db_name="$(get_env_value DB_DATABASE)"
  db_name="${db_name:-myconnect}"
  db_user="$(get_env_value DB_USERNAME)"
  db_user="${db_user:-myconnect}"
  db_pass="$(get_env_value DB_PASSWORD)"
  region="$(get_env_value AWS_DEFAULT_REGION)"
  region="${region:-ap-south-1}"
  bucket="$(get_env_value AWS_BACKUPS_BUCKET)"
  bucket="${bucket:-myconnect-backups-private}"

  if [[ -z "$db_pass" ]]; then
    log_err "DB_PASSWORD is missing in .env."
    exit 1
  fi

  local active_compose="$COMPOSE_FILE"
  local mysql_service="mysql"
  if [[ "$upload" != "true" && -f "${REPO_ROOT}/docker-compose.yml" ]]; then
    if (cd "$REPO_ROOT" && docker compose ps --status running --services | grep -qx mysql); then
      active_compose="${REPO_ROOT}/docker-compose.yml"
    fi
  fi

  timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
  tmp_dir="$(mktemp -d)"
  dump_file="${tmp_dir}/${db_name}-${timestamp}.sql.gz"
  trap 'rm -rf "'"$tmp_dir"'"' EXIT

  log_info "Creating consistent MySQL 8 dump for database '${db_name}'..."
  (
    cd "$REPO_ROOT"
    docker compose -f "$active_compose" exec -T -e MYSQL_PWD="$db_pass" "$mysql_service" \
      mysqldump --no-tablespaces --single-transaction --routines --triggers --quick -u"$db_user" "$db_name"
  ) | gzip -c > "$dump_file"

  local byte_size
  byte_size="$(wc -c < "$dump_file" | tr -d ' ')"
  if [[ "$byte_size" -le 20 ]]; then
    log_err "Backup dump appears empty (${byte_size} bytes)."
    exit 1
  fi
  log_ok "Database dump compressed (${byte_size} bytes)."

  if [[ "$upload" == "true" ]]; then
    require_cmd aws
    export AWS_ACCESS_KEY_ID="$(get_env_value AWS_ACCESS_KEY_ID)"
    export AWS_SECRET_ACCESS_KEY="$(get_env_value AWS_SECRET_ACCESS_KEY)"
    export AWS_DEFAULT_REGION="$region"
    s3_key="db/${db_name}-${timestamp}.sql.gz"

    aws s3 cp "$dump_file" "s3://${bucket}/${s3_key}" --sse AES256 --only-show-errors
    log_ok "Uploaded encrypted backup to s3://${bucket}/${s3_key} (SSE-S3 AES256)."
  else
    log_info "Dry-run complete (no AWS S3 upload performed; temp dump deleted)."
  fi
}

case "$MODE" in
  --dry-run)
    run_backup false
    ;;
  --upload)
    run_backup true
    ;;
  --help|-h)
    usage
    ;;
  *)
    usage
    exit 1
    ;;
esac
