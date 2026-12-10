#!/usr/bin/env bash
# Reusable AWS S3 readiness & private bucket setup helper for MY CONNECT (upcoming B11 recordings milestone).
# Never creates billable AWS resources unless explicitly invoked with `--provision-bucket --confirm-billable`.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

usage() {
  cat <<'EOF'
Usage: scripts/setup-aws.sh [--check | --preflight | --demo-recording | --iam-template | --configure-credentials | --provision-bucket --confirm-billable]

Options:
  --check                                  Verify AWS CLI, local .env S3/recording settings, and (if configured) IAM identity & bucket access (read-only).
  --preflight                              Run B11 recording ingestion, SSRF, S3, and admin policy Pest tests using fake S3 storage.
  --demo-recording                         Run synthetic end-to-end recording webhook -> private ingestion -> admin playback demo (auto-cleaned).
  --iam-template                           Output least-privilege AWS IAM policy JSON scoped strictly to the configured bucket.
  --configure-credentials                  Securely prompt for AWS IAM keys (hidden secret), region, and bucket name into .env.
  --provision-bucket --confirm-billable    Idempotently create and harden private S3 bucket (Public Access Block, SSE-S3, TLS-only policy).
EOF
}

export_aws_env_from_dotenv() {
  local key secret region
  key="$(get_env_value AWS_ACCESS_KEY_ID)"
  secret="$(get_env_value AWS_SECRET_ACCESS_KEY)"
  region="$(get_env_value AWS_DEFAULT_REGION)"
  region="${region:-ap-south-1}"

  if [[ -n "$key" && -n "$secret" ]]; then
    export AWS_ACCESS_KEY_ID="$key"
    export AWS_SECRET_ACCESS_KEY="$secret"
  fi
  export AWS_DEFAULT_REGION="$region"
}

check_aws() {
  require_cmd aws
  require_env_file

  local region bucket disk key_val secret_val rec_enabled rec_consent
  region="$(get_env_value AWS_DEFAULT_REGION)"
  region="${region:-ap-south-1}"
  bucket="$(get_env_value AWS_BUCKET)"
  bucket="${bucket:-myconnect-recordings-private}"
  disk="$(get_env_value RECORDINGS_DISK)"
  disk="${disk:-s3}"
  rec_enabled="$(get_env_value PLIVO_RECORDING_ENABLED)"
  rec_enabled="${rec_enabled:-false}"
  rec_consent="$(get_env_value PLIVO_RECORDING_CONSENT_CONFIRMED)"
  rec_consent="${rec_consent:-false}"
  key_val="$(get_env_value AWS_ACCESS_KEY_ID)"
  secret_val="$(get_env_value AWS_SECRET_ACCESS_KEY)"

  if docker_compose_app_php -r 'require "vendor/autoload.php"; exit(class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class) ? 0 : 1);' >/dev/null 2>&1; then
    log_ok "league/flysystem-aws-s3-v3 driver is installed."
  else
    log_warn "league/flysystem-aws-s3-v3 is not installed in vendor autoload."
  fi

  log_info "AWS S3 & recording summary: region=${region}, bucket=${bucket}, RECORDINGS_DISK=${disk}, PLIVO_RECORDING_ENABLED=${rec_enabled}, PLIVO_RECORDING_CONSENT_CONFIRMED=${rec_consent}"
  log_info "AWS credentials in .env: AWS_ACCESS_KEY_ID=$([[ -n "$key_val" ]] && echo "SET(len=${#key_val})" || echo "EMPTY"), AWS_SECRET_ACCESS_KEY=$([[ -n "$secret_val" ]] && echo "SET(len=${#secret_val})" || echo "EMPTY")"

  export_aws_env_from_dotenv
  local caller_arn
  caller_arn="$(aws sts get-caller-identity --query 'Arn' --output text 2>/dev/null || true)"
  if [[ -z "$caller_arn" ]]; then
    log_warn "AWS caller identity is not authenticated yet (normal prior to B11). No cloud calls executed."
    return 2
  fi
  log_ok "AWS authenticated identity verified (${caller_arn})."

  if aws s3api head-bucket --bucket "$bucket" >/dev/null 2>&1; then
    log_ok "Private bucket s3://${bucket} exists and is reachable."
    local pab
    pab="$(aws s3api get-public-access-block --bucket "$bucket" 2>/dev/null || true)"
    if [[ "$pab" == *'"BlockPublicAcls": true'* && "$pab" == *'"RestrictPublicBuckets": true'* ]]; then
      log_ok "Public Access Block is enabled on s3://${bucket}."
    else
      log_warn "Public Access Block appears incomplete on s3://${bucket}."
    fi
  else
    log_info "Bucket s3://${bucket} does not exist yet or is not accessible (will be provisioned at B11 with --provision-bucket --confirm-billable)."
  fi
}

configure_credentials() {
  require_env_file
  if [[ ! -t 0 ]]; then
    log_err "Interactive TTY required so AWS secret access keys never enter shell history."
    exit 1
  fi

  local access_key secret_key region bucket
  printf 'AWS Access Key ID (leave blank to keep existing): '
  read -r access_key
  printf 'AWS Secret Access Key (hidden, leave blank to keep existing): '
  read -r -s secret_key
  printf '\n'
  printf 'AWS Region [ap-south-1]: '
  read -r region
  printf 'Private S3 Bucket Name [myconnect-recordings-private]: '
  read -r bucket

  [[ -n "$access_key" ]] && upsert_env_value AWS_ACCESS_KEY_ID "$access_key"
  [[ -n "$secret_key" ]] && upsert_env_value AWS_SECRET_ACCESS_KEY "$secret_key"
  upsert_env_value AWS_DEFAULT_REGION "${region:-$(get_env_value AWS_DEFAULT_REGION)}"
  upsert_env_value AWS_BUCKET "${bucket:-$(get_env_value AWS_BUCKET)}"
  upsert_env_value RECORDINGS_DISK "s3"

  unset access_key secret_key
  docker_compose_artisan config:clear >/dev/null 2>&1 || true
  log_ok "Saved AWS S3 configuration into untracked .env safely."
}

provision_bucket() {
  local confirm="${1:-}"
  if [[ "$confirm" != "--confirm-billable" ]]; then
    log_err "Refusing to create billable S3 resources without explicit '--confirm-billable'."
    exit 1
  fi

  require_cmd aws
  require_env_file
  export_aws_env_from_dotenv

  local region bucket
  region="$(get_env_value AWS_DEFAULT_REGION)"
  region="${region:-ap-south-1}"
  bucket="$(get_env_value AWS_BUCKET)"
  bucket="${bucket:-myconnect-recordings-private}"

  aws sts get-caller-identity --output json >/dev/null

  if aws s3api head-bucket --bucket "$bucket" >/dev/null 2>&1; then
    log_ok "Bucket s3://${bucket} already exists (idempotent)."
  else
    log_info "Creating private S3 bucket s3://${bucket} in ${region}..."
    if [[ "$region" == "us-east-1" ]]; then
      aws s3api create-bucket --bucket "$bucket" --region "$region" >/dev/null
    else
      aws s3api create-bucket \
        --bucket "$bucket" \
        --region "$region" \
        --create-bucket-configuration "LocationConstraint=${region}" >/dev/null
    fi
    log_ok "Created S3 bucket s3://${bucket}."
  fi

  log_info "Applying Public Access Block (all 4 public locks enabled)..."
  aws s3api put-public-access-block \
    --bucket "$bucket" \
    --public-access-block-configuration \
    'BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true'

  log_info "Enabling SSE-S3 (AES256) default bucket encryption..."
  aws s3api put-bucket-encryption \
    --bucket "$bucket" \
    --server-side-encryption-configuration \
    '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"AES256"}}]}'

  log_info "Enforcing TLS-only (Deny insecure HTTP) bucket policy..."
  local policy
  policy="$(cat <<EOF
{"Version":"2012-10-17","Statement":[{"Sid":"DenyInsecureTransport","Effect":"Deny","Principal":"*","Action":"s3:*","Resource":["arn:aws:s3:::${bucket}","arn:aws:s3:::${bucket}/*"],"Condition":{"Bool":{"aws:SecureTransport":"false"}}}]}
EOF
)"
  aws s3api put-bucket-policy --bucket "$bucket" --policy "$policy"
  log_ok "Private recordings bucket s3://${bucket} is hardened and ready for B11."
}

print_iam_template() {
  require_env_file
  local bucket
  bucket="$(get_env_value AWS_BUCKET)"
  bucket="${bucket:-myconnect-recordings-private}"
  cat <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "MyConnectRecordingsBucketList",
      "Effect": "Allow",
      "Action": [
        "s3:ListBucket"
      ],
      "Resource": "arn:aws:s3:::${bucket}",
      "Condition": {
        "StringLike": {
          "s3:prefix": ["recordings/*"]
        }
      }
    },
    {
      "Sid": "MyConnectRecordingsObjectAccess",
      "Effect": "Allow",
      "Action": [
        "s3:PutObject",
        "s3:GetObject",
        "s3:DeleteObject"
      ],
      "Resource": "arn:aws:s3:::${bucket}/recordings/*"
    }
  ]
}
EOF
}

run_preflight() {
  check_backend_prerequisites
  log_info "Running B11 call recording & admin playback Pest preflight suite (fake S3 storage)..."
  docker_compose_app_php artisan test tests/Feature/Recordings
  log_ok "B11 recording preflight suite passed."
}

run_demo_recording() {
  check_backend_prerequisites
  log_info "Running B11 synthetic recording ingestion & admin playback demo (auto-cleaned)..."
  docker_compose_app_php scripts/demo-recording-flow.php
  log_ok "B11 synthetic recording demo passed."
}

main() {
  local mode="${1:---check}"
  case "$mode" in
    --check)
      check_aws
      ;;
    --preflight)
      run_preflight
      ;;
    --demo-recording)
      run_demo_recording
      ;;
    --iam-template)
      print_iam_template
      ;;
    --configure-credentials)
      configure_credentials
      ;;
    --provision-bucket)
      provision_bucket "${2:-}"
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
