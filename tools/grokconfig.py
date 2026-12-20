"""Shared settings for the grok Python tools.

Site-specific values come from tools/grok.env (copy tools/grok.env.example).
Environment variables override grok.env.
"""
import os
import shlex
import subprocess

TOOLS_DIR = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(TOOLS_DIR)


def _read_env_file():
    path = os.path.join(TOOLS_DIR, "grok.env")
    vals = {}
    if not os.path.isfile(path):
        return vals
    with open(path) as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, value = line.split("=", 1)
            key = key.strip()
            if key.startswith("export "):
                key = key[7:].strip()
            value = value.strip()
            if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
                value = value[1:-1]
            vals[key] = value
    return vals


_FILE = _read_env_file()


def get(name, default=None, required=False):
    value = os.environ.get(name, _FILE.get(name, default))
    if required and not value:
        raise SystemExit(
            "ERROR: %s is not set. Copy tools/grok.env.example to tools/grok.env and edit it." % name
        )
    return value


REMOTE = get("GROK_REMOTE")
RDOC = get("GROK_REMOTE_DOCROOT")
LIVE_URL = get("GROK_LIVE_URL")
LOCAL_URL = get("GROK_LOCAL_URL", "http://localhost:8080")
SITE = get("GROK_LOCAL_PATH")
STATE_DIR = get("GROK_STATE_DIR") or os.path.join(ROOT, ".grok-state")
SNAPSHOT_DIR = get("GROK_SNAPSHOT_DIR") or os.path.join(STATE_DIR, "undo-snapshots")
REPORT_DIR = get("GROK_REPORT_DIR") or os.path.join(STATE_DIR, "reports")
CACHE_PURGE = get("GROK_REMOTE_CACHE_PURGE", "") or ""
SSH_OPTS = shlex.split(get("GROK_SSH_OPTS", "-o BatchMode=yes"))


def require_remote():
    get("GROK_REMOTE", required=True)
    get("GROK_REMOTE_DOCROOT", required=True)


def local_wp_cmd():
    raw = get("GROK_LOCAL_WP", "wp")
    cmd = shlex.split(raw)
    if not SITE:
        raise SystemExit(
            "ERROR: GROK_LOCAL_PATH is not set. Copy tools/grok.env.example to tools/grok.env and edit it."
        )
    return cmd + ["--path=" + SITE, "--require=" + os.path.join(ROOT, "command.php")]


def wpl(*args, stdin=None):
    env = os.environ.copy()
    env.setdefault("GROK_UNDO_DIR", os.path.join(STATE_DIR, "undo"))
    return subprocess.run(local_wp_cmd() + list(args), input=stdin, capture_output=True, text=True, env=env)


def ssh(cmd, stdin=None):
    require_remote()
    return subprocess.run(["ssh", *SSH_OPTS, REMOTE, cmd], input=stdin, capture_output=True, text=True)


def wpr(*args, stdin=None):
    require_remote()
    cmd = "cd %s && wp %s" % (shlex.quote(RDOC), " ".join(shlex.quote(a) for a in args))
    return ssh(cmd, stdin)
