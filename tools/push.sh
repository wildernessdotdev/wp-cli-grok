#!/usr/bin/env bash
# push.sh --dry-run | --yes   [--files-only|--db-only] [--delete] [--keep-old] [--force]
# Refuses to run if live changed since the last pull (tools/guard.py); --force overrides with a warning.
# Push the local copy to live.
#  files: rsync of wp-content/{themes,plugins,uploads} only (never wp-config.php or anything outside wp-content).
#  db:    every prefixed table except users/usermeta is streamed into gstg_* staging tables on live,
#         search-replaced there, then swapped in with ONE atomic RENAME TABLE. The old tables are kept only
#         until a smoke test passes, then dropped (rolled back automatically if it fails). Nothing is written
#         to disk on the server.
set -euo pipefail
. "$(dirname "$0")/env.sh"
DRY=; DO_FILES=1; DO_DB=1; DEL=; KEEP=0; FORCE=
for a in "$@"; do case $a in --dry-run) DRY=1;; --yes) DRY=0;; --files-only) DO_DB=0;; --db-only) DO_FILES=0;; --delete) DEL=--delete;; --keep-old) KEEP=1;; --force) FORCE=--force;; *) die "unknown arg $a";; esac; done
[ -n "$DRY" ] || die "pass --dry-run to preview or --yes to push"
grok_need GROK_REMOTE
grok_need GROK_REMOTE_DOCROOT
grok_need GROK_LIVE_URL
grok_need GROK_LOCAL_PATH
T0=$(date +%s.%N)
log "guard: has live changed since the last pull?"
if [ $DRY = 1 ]; then python3 "$(dirname "$0")/guard.py" check || echo "   (dry run continues; a real push would stop here)" >&2
else python3 "$(dirname "$0")/guard.py" check $FORCE || exit 1; fi
PREFIX=$(grok_local_wp db prefix | tr -d "\r")
[ -n "$PREFIX" ] || die "could not read the local table prefix"
SKIP_TABLES="${PREFIX}users ${PREFIX}usermeta"
EXCL=(--exclude=object-cache.php --exclude=/cache/ --exclude=debug.log --exclude=/upgrade/)

if [ $DO_FILES = 1 ]; then
  for d in themes plugins uploads; do
    log "files: wp-content/$d -> live $([ $DRY = 1 ] && echo '(dry run)')"
    rsync -az --checksum $DEL --itemize-changes $([ $DRY = 1 ] && echo -n) "${EXCL[@]}" "$GROK_LOCAL_PATH/wp-content/$d/" "$GROK_REMOTE:$GROK_REMOTE_DOCROOT/wp-content/$d/" | grep -v '^\.' | sed 's/^/   /' | head -30 || true
  done
fi

if [ $DO_DB = 1 ]; then
  TABLES=$(grok_local_wp db tables --all-tables-with-prefix --format=csv | tr ',' '\n' | grep -vxF -f <(tr ' ' '\n' <<<"$SKIP_TABLES") | tr '\n' ' ')
  if [ $DRY = 1 ]; then
    log "db (dry run): would replace these live tables (users/usermeta are never sent):"
    for t in $TABLES; do printf '   %-28s %s rows\n' "$t" "$(grok_local_wp db query "SELECT COUNT(*) FROM $t" --skip-column-names)"; done
    log "db (dry run): URL replacements that would be made on the staging tables:"
    GROK_UNDO_SKIP=1 grok_local_wp search-replace "$GROK_LOCAL_URL" "$GROK_LIVE_URL" $TABLES --all-tables --dry-run --format=count | sed 's/^/   /'
    log "db (dry run): live tables that would be left untouched:"
    comm -13 <(tr ' ' '\n' <<<"$TABLES" | sort) <(grok_remote_wp db tables --all-tables-with-prefix --format=csv | tr ',' '\n' | sort) | sed 's/^/   /'
  else
    drop_prefixed() { local list; list=$(grok_ssh "cd $GROK_REMOTE_DOCROOT && wp db query \"SELECT GROUP_CONCAT(table_name) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE '$1%'\" --skip-column-names" | tr -d '\r'); if [ -n "$list" ] && [ "$list" != NULL ]; then grok_ssh "cd $GROK_REMOTE_DOCROOT && wp db query 'DROP TABLE $list'"; echo "$list"; fi; }
    log "db: clearing any leftover $GROK_STAGING_PREFIX*/$GROK_OLD_PREFIX* tables on live"
    drop_prefixed "${GROK_STAGING_PREFIX%_}\\\\_" >/dev/null; drop_prefixed "${GROK_OLD_PREFIX%_}\\\\_" >/dev/null
    trap 'echo "push failed before the swap: dropping staging tables; live is unchanged" >&2; drop_prefixed "${GROK_STAGING_PREFIX%_}\\\\_" >/dev/null' ERR
    log "db: streaming local tables into $GROK_STAGING_PREFIX* on live"
    # shellcheck disable=SC2086
    grok_local_wp db export - --tables="$(echo $TABLES | tr ' ' ',')" --single-transaction --quick 2>/dev/null \
      | python3 -u -c "
import sys,re
pat=re.compile(rb'^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|LOCK TABLES|/\*!40000 ALTER TABLE|-- Dumping data for table|-- Table structure for table) \x60$PREFIX')
for line in sys.stdin.buffer:
    sys.stdout.buffer.write(pat.sub(lambda m: m.group(1)+b' \x60$GROK_STAGING_PREFIX', line, count=1))
" | grok_ssh "cd $GROK_REMOTE_DOCROOT && wp db import - --quiet"
    STGT=$(for t in $TABLES; do echo -n "$GROK_STAGING_PREFIX${t#$PREFIX} "; done)
    log "db: search-replace $GROK_LOCAL_URL -> $GROK_LIVE_URL on staging tables"
    grok_ssh "cd $GROK_REMOTE_DOCROOT && GROK_UNDO_SKIP=1 wp search-replace '$GROK_LOCAL_URL' '$GROK_LIVE_URL' $STGT --all-tables --format=count && GROK_UNDO_SKIP=1 wp search-replace '${GROK_LOCAL_URL//\//\\/}' '${GROK_LIVE_URL//\//\\/}' $STGT --all-tables --format=count >/dev/null" | sed 's/^/   replacements: /' >&2
    LIVET=$(grok_remote_wp db tables --all-tables-with-prefix --format=csv | tr ',' '\n')
    REN=(); BACK=()
    for t in $TABLES; do
      s="$GROK_STAGING_PREFIX${t#$PREFIX}"; o="$GROK_OLD_PREFIX${t#$PREFIX}"
      if grep -qxF "$t" <<<"$LIVET"; then REN+=("\`$t\` TO \`$o\`" "\`$s\` TO \`$t\`"); BACK+=("\`$t\` TO \`$s\`" "\`$o\` TO \`$t\`"); else REN+=("\`$s\` TO \`$t\`"); BACK+=("\`$t\` TO \`$s\`"); fi
    done
    SQL="RENAME TABLE $(IFS=,; echo "${REN[*]}")"
    log "db: atomic swap (one RENAME TABLE, ${#REN[@]} renames)"
    grok_ssh "cd $GROK_REMOTE_DOCROOT && wp db query $(printf '%q' "$SQL")"
    trap - ERR
    grok_ssh "cd $GROK_REMOTE_DOCROOT && wp cache flush --quiet; ${GROK_REMOTE_CACHE_PURGE:-true} 2>/dev/null || true"
    log "smoke test after swap"
    SMOKE=$(grok_ssh "cd $GROK_REMOTE_DOCROOT && wp grok health --skip-remote --skip-checksums --format=json" | python3 -c "import sys,json; d=json.load(sys.stdin); c=[x for x in d['checks'] if x['check'].startswith('smoke')][0]; print(c['status'], c['summary'])")
    echo "   $SMOKE" >&2
    if [[ $SMOKE != OK* ]]; then
      log "smoke test FAILED: rolling back the swap"
      grok_ssh "cd $GROK_REMOTE_DOCROOT && wp db query $(printf '%q' "RENAME TABLE $(IFS=,; echo "${BACK[*]}")") && wp cache flush --quiet; ${GROK_REMOTE_CACHE_PURGE:-true} 2>/dev/null || true"
      drop_prefixed "${GROK_STAGING_PREFIX%_}\\\\_" >/dev/null
      die "push rolled back; live is unchanged"
    fi
    if [ $KEEP = 0 ]; then log "dropping previous tables $GROK_OLD_PREFIX*"; drop_prefixed "${GROK_OLD_PREFIX%_}\\\\_" | tr ',' ' ' | wc -w | sed 's/^/   dropped: /;s/$/ tables/' >&2; fi
    LEFT=$(grok_ssh "cd $GROK_REMOTE_DOCROOT && wp db query \"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND (table_name LIKE '${GROK_STAGING_PREFIX%_}\\\\_%' OR table_name LIKE '${GROK_OLD_PREFIX%_}\\\\_%')\" --skip-column-names")
    echo "   leftover staging/old tables on live: $LEFT" >&2
  fi
fi
[ $DRY = 1 ] || python3 "$(dirname "$0")/guard.py" record
printf 'push %s in %.1fs\n' "$([ $DRY = 1 ] && echo 'dry run finished' || echo finished)" "$(echo "$(date +%s.%N) - $T0" | bc)" >&2
