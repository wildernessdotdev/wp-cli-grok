#!/usr/bin/env bash
# pull.sh [--dry-run] [--files-only|--db-only]
# Copy the live site down to the local copy. The DB streams over SSH (nothing is written on the server).
set -euo pipefail
. "$(dirname "$0")/env.sh"
DRY=0; DO_FILES=1; DO_DB=1
for a in "$@"; do case $a in --dry-run) DRY=1;; --files-only) DO_DB=0;; --db-only) DO_FILES=0;; *) die "unknown arg $a";; esac; done
grok_need GROK_REMOTE
grok_need GROK_REMOTE_DOCROOT
grok_need GROK_LIVE_URL
grok_need GROK_LOCAL_PATH
mkdir -p "$GROK_STATE_DIR"
T0=$(date +%s.%N)
mkdir -p "$GROK_LOCAL_PATH" "$GROK_STATE_DIR/tmp"
EXCL=(--exclude=/wp-config.php --exclude=/wp-content/object-cache.php --exclude=/wp-content/cache/ --exclude=/wp-content/debug.log --exclude=/wp-content/upgrade/ --exclude=/.user.ini)
if [ $DO_FILES = 1 ]; then
  log "files: live -> local"
  if [ $DRY = 1 ]; then
    rsync -azn --delete --itemize-changes "${EXCL[@]}" "$GROK_REMOTE:$GROK_REMOTE_DOCROOT/" "$GROK_LOCAL_PATH/" | grep -v '^\.' | head -40 || true
  else
    rsync -az --delete --stats "${EXCL[@]}" "$GROK_REMOTE:$GROK_REMOTE_DOCROOT/" "$GROK_LOCAL_PATH/" | grep -E 'Number of regular files transferred|Total transferred file size' | sed 's/^/   /' >&2 || true
  fi
fi
if [ $DO_DB = 1 ]; then
  if [ $DRY = 1 ]; then
    log "db (dry run): would stream 'wp db export -' from live, import locally, then search-replace $GROK_LIVE_URL -> $GROK_LOCAL_URL"
    grok_remote_wp db tables --all-tables-with-prefix --format=csv | tr ',' '\n' | sed 's/^/   /'
  else
    if [ ! -f "$GROK_LOCAL_PATH/wp-config.php" ]; then
      PREFIX=$(grok_remote_wp db prefix | tr -d '\r')
      [ -n "$PREFIX" ] || die "could not read the live table prefix"
      log "creating local wp-config.php"
      grok_local_wp config create --dbname="${GROK_LOCAL_DB_NAME:-grok_local}" --dbuser="${GROK_LOCAL_DB_USER:-grok_local}" --dbpass="${GROK_LOCAL_DB_PASS:-grok_local}" --dbhost="${GROK_LOCAL_DB_HOST:-127.0.0.1}" --dbprefix="$PREFIX" --skip-check --quiet
      grok_local_wp config set WP_ENVIRONMENT_TYPE local --quiet
      grok_local_wp config set DISABLE_WP_CRON true --raw --quiet
    fi
    log "db: streaming export from live"
    grok_ssh "cd $(printf "%q" "$GROK_REMOTE_DOCROOT") && wp db export - --single-transaction --quick 2>/dev/null" | gzip -1 > "$GROK_STATE_DIR/tmp/live.sql.gz"
    ls -l "$GROK_STATE_DIR/tmp/live.sql.gz" | awk '{print "   dump (gzip): " $5 " bytes"}' >&2
    grok_local_wp db reset --yes --quiet
    gunzip -c "$GROK_STATE_DIR/tmp/live.sql.gz" | grok_local_wp db import - --quiet
    rm -f "$GROK_STATE_DIR/tmp/live.sql.gz"
    log "db: search-replace $GROK_LIVE_URL -> $GROK_LOCAL_URL"
    GROK_UNDO_SKIP=1 grok_local_wp search-replace "$GROK_LIVE_URL" "$GROK_LOCAL_URL" --all-tables-with-prefix --format=count | sed 's/^/   replacements: /' >&2
    GROK_UNDO_SKIP=1 grok_local_wp search-replace "${GROK_LIVE_URL//\//\\/}" "${GROK_LOCAL_URL//\//\\/}" --all-tables-with-prefix --format=count >/dev/null
    grok_local_wp cache flush --quiet || true
  fi
fi
[ $DRY = 1 ] || python3 "$(dirname "$0")/guard.py" record
printf 'pull finished in %.1fs\n' "$(echo "$(date +%s.%N) - $T0" | bc)" >&2
