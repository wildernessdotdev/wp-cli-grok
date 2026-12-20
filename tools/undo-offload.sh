#!/usr/bin/env bash
# undo-offload.sh : move undo snapshots off the server onto this computer (rsync --remove-source-files).
# undo-offload.sh --restore <id> : restore a snapshot kept here on live without writing it to the server.
set -euo pipefail
. "$(dirname "$0")/env.sh"
grok_need GROK_REMOTE
grok_need GROK_REMOTE_DOCROOT
DEST="$GROK_SNAPSHOT_DIR"
mkdir -p "$DEST/undone"
if [ "${1:-}" = --restore ]; then
  f="$DEST/${2:-}.json"; [ -f "$f" ] || die "no $f"
  grok_ssh "cd $(printf '%q' "$GROK_REMOTE_DOCROOT") && wp grok undo --stdin" < "$f" && mv "$f" "$DEST/undone/"
  exit
fi
rsync -a --remove-source-files "$GROK_REMOTE:.wp-cli/grok-undo/" "$DEST/" 2>/dev/null || true
grok_ssh 'rmdir ~/.wp-cli/grok-undo 2>/dev/null; true'
ls -1 "$DEST" | grep -c '\.json$' | sed 's/^/snapshots kept here: /' || true
grok_ssh 'ls ~/.wp-cli/grok-undo 2>/dev/null | wc -l' | sed 's/^/snapshots left on server: /'
