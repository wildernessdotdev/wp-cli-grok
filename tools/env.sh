# Shared settings for the grok tools. Source me from the other scripts.
#
# Site-specific values live in tools/grok.env (copy tools/grok.env.example).
# Environment variables override grok.env.

GROK_TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
GROK_ROOT="$(cd "$GROK_TOOLS_DIR/.." && pwd)"

if [ -f "$GROK_TOOLS_DIR/grok.env" ]; then
  set -a
  # shellcheck disable=SC1091
  . "$GROK_TOOLS_DIR/grok.env"
  set +a
fi

grok_need() {
  local name="$1"
  if [ -z "${!name:-}" ]; then
    printf 'ERROR: %s is not set. Copy tools/grok.env.example to tools/grok.env and edit it.\n' "$name" >&2
    exit 1
  fi
}

GROK_STATE_DIR="${GROK_STATE_DIR:-$GROK_ROOT/.grok-state}"
GROK_SNAPSHOT_DIR="${GROK_SNAPSHOT_DIR:-$GROK_STATE_DIR/undo-snapshots}"
GROK_REPORT_DIR="${GROK_REPORT_DIR:-$GROK_STATE_DIR/reports}"
GROK_STAGING_PREFIX="${GROK_STAGING_PREFIX:-gstg_}"
GROK_OLD_PREFIX="${GROK_OLD_PREFIX:-gold_}"
GROK_LOCAL_URL="${GROK_LOCAL_URL:-http://localhost:8080}"
GROK_SSH_OPTS="${GROK_SSH_OPTS:--o BatchMode=yes}"

# Local WP-CLI. GROK_LOCAL_WP is a command string, for example "wp" or "php wp-cli.phar".
grok_local_wp() {
  local -a cmd
  if [ -n "${GROK_LOCAL_WP:-}" ]; then
    # shellcheck disable=SC2206
    cmd=( ${GROK_LOCAL_WP} )
  else
    cmd=( wp )
  fi
  "${cmd[@]}" --path="${GROK_LOCAL_PATH:?Set GROK_LOCAL_PATH in tools/grok.env}" --require="$GROK_ROOT/command.php" "$@"
}

grok_remote_wp() {
  grok_need GROK_REMOTE
  grok_need GROK_REMOTE_DOCROOT
  local q
  q=$(printf '%q ' "$@")
  # shellcheck disable=SC2086
  ssh $GROK_SSH_OPTS "$GROK_REMOTE" "cd $(printf '%q' "$GROK_REMOTE_DOCROOT") && wp $q"
}

grok_ssh() {
  grok_need GROK_REMOTE
  # shellcheck disable=SC2086
  ssh $GROK_SSH_OPTS "$GROK_REMOTE" "$@"
}

log() { printf '\033[1;32m==>\033[0m %s\n' "$*" >&2; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
