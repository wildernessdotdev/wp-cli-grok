#!/usr/bin/env bash
# weekly-pass.sh [--dry-run|--test-rollback]: one-command weekly update pass. See weekly_pass.py.
exec python3 "$(dirname "$0")/weekly_pass.py" "$@"
