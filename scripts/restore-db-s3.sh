#!/usr/bin/env bash
# Restores one explicitly named encrypted S3 backup into the production MySQL database.
# This is destructive by design and requires both an exact key and confirmation flag.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/restore-db-s3.sh --from-s3 <db/backup.sql.gz> --confirm-restore

Downloads the named backup from the private AWS_BACKUPS_BUCKET and replaces the configured
database contents. Take and verify a fresh backup first. This never accepts an S3 wildcard.
EOF
}

key=""
confirmed=false
while [[ $# -gt 0 ]]; do
  case "$1" in
    --from-s3) key="${2:-}"; shift 2 ;;
    --confirm-restore) confirmed=true; shift ;;
    --help|-h) usage; exit 0 ;;
    *) usage; exit 1 ;;
  esac
done

if [[ "$confirmed" != true || ! "$key" =~ ^db/[A-Za-z0-9._-]+\.sql\.gz$ ]]; then
  log_err "Supply one exact db/*.sql.gz key and --confirm-restore."
  usage
  exit 1
fi

require_env_file
require_cmd docker
require_cmd aws

db_name="$(get_env_value DB_DATABASE)"
db_name="${db_name:-myconnect}"
db_user="$(get_env_value DB_USERNAME)"
db_user="${db_user:-myconnect}"
db_pass="$(get_env_value DB_PASSWORD)"
bucket="$(get_env_value AWS_BACKUPS_BUCKET)"
bucket="${bucket:-myconnect-backups-private}"
region="$(get_env_value AWS_DEFAULT_REGION)"
region="${region:-ap-south-1}"

if [[ -z "$db_pass" ]]; then
  log_err "DB_PASSWORD is missing in .env."
  exit 1
fi

tmp_dir="$(mktemp -d)"
dump_file="${tmp_dir}/restore.sql.gz"
trap 'rm -rf "'"$tmp_dir"'"' EXIT

export AWS_ACCESS_KEY_ID="$(get_env_value AWS_ACCESS_KEY_ID)"
export AWS_SECRET_ACCESS_KEY="$(get_env_value AWS_SECRET_ACCESS_KEY)"
export AWS_DEFAULT_REGION="$region"

log_info "Downloading the explicitly selected encrypted backup s3://${bucket}/${key}..."
aws s3 cp "s3://${bucket}/${key}" "$dump_file" --only-show-errors
gzip -t "$dump_file"

log_warn "Restoring '${db_name}' from '${key}'. The configured database will be replaced."
gunzip -c "$dump_file" | (cd "$REPO_ROOT" && docker compose -f docker-compose.prod.yml exec -T -e MYSQL_PWD="$db_pass" mysql mysql -u"$db_user" "$db_name")

log_ok "Restore completed. Run migrations and curl the authenticated health checks before reopening traffic."
