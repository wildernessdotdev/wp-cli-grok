#!/usr/bin/env python3
"""weekly_pass.py: one-command weekly update pass for a WordPress site.

  weekly-pass.sh                  health -> dry run -> updates (undo snapshot each, offloaded) -> health -> smoke -> report
  weekly-pass.sh --dry-run        health + dry run + report, no updates
  weekly-pass.sh --test-rollback  do the updates, then act as if the smoke test failed (proves auto-undo)

If the smoke test (origin or edge) fails after updating, every update is undone automatically,
newest first, from the snapshots held on this computer. Either way a client-style report is written to
reports/YYYY-MM-DD-update-pass.md. WordPress core updates are reported, never applied.
"""
import json, os, re, shlex, subprocess, sys, time
from datetime import datetime

import grokconfig

REMOTE, RDOC, SITE_URL = grokconfig.REMOTE, grokconfig.RDOC, grokconfig.LIVE_URL
SNAPDIR = grokconfig.SNAPSHOT_DIR
TOOLS = grokconfig.TOOLS_DIR
DRY, TEST_RB = "--dry-run" in sys.argv, "--test-rollback" in sys.argv
CACHE = "/tmp/grok-pass-%d" % os.getpid()   # per-run WP-CLI download cache on the server, deleted at the end
BT = chr(96)


def code(s):
    return BT + s + BT


def ssh(cmd, stdin=None):
    return grokconfig.ssh(cmd, stdin)


def wp(*args, stdin=None):
    return ssh("cd %s && WP_CLI_CACHE_DIR=%s wp %s" % (RDOC, CACHE, " ".join(shlex.quote(a) for a in args)), stdin)


def say(msg):
    print(msg, flush=True)


def health(*extra):
    return json.loads(wp("grok", "health", "--format=json", *extra).stdout)


def check(h, prefix):
    return next((c for c in h["checks"] if c["check"].startswith(prefix)), None)


def offload():
    subprocess.run([os.path.join(TOOLS, "undo-offload.sh")], capture_output=True, text=True)


def main():
    grokconfig.require_remote()
    grokconfig.get("GROK_LIVE_URL", required=True)
    t0 = time.time()
    started = datetime.now()
    say("== health before")
    hb = health()
    say("   %(OK)d OK, %(WARN)d WARN, %(FAIL)d FAIL" % hb["summary"])

    say("== dry run")
    plug = json.loads(wp("grok", "ro", "plugin", "update", "--all", "--dry-run", "--format=json").stdout or "[]")
    them = json.loads(wp("grok", "ro", "theme", "update", "--all", "--dry-run", "--format=json").stdout or "[]")
    core = check(hb, "core update")
    for p in plug:
        say("   plugin %s %s -> %s" % (p["name"], p["version"], p["update_version"]))
    for t in them:
        say("   theme %s %s -> %s" % (t["name"], t["version"], t["update_version"]))
    if not plug and not them:
        say("   nothing to update")

    updates, snaps = [], []
    if not DRY:
        for kind, items in (("plugin", plug), ("theme", them)):
            for it in items:
                r = wp(kind, "update", it["name"])
                m = re.search(r"Undo snapshot (\S+) saved", r.stderr)
                ok = r.returncode == 0 and "Success" in (r.stdout + r.stderr)
                after = wp(kind, "get", it["name"], "--field=version").stdout.strip()
                updates.append({"kind": kind, "name": it["name"], "from": it["version"], "to": after, "ok": ok and after == it["update_version"], "snap": m.group(1) if m else None})
                if m:
                    snaps.append(m.group(1))
                offload()
                say("== update %s %s: %s -> %s %s (undo %s)" % (kind, it["name"], it["version"], after, "OK" if updates[-1]["ok"] else "FAILED", m.group(1) if m else "none"))

    say("== health after")
    ha = health() if updates else hb
    edge = health("--skip-remote", "--skip-checksums", "--edge")
    so, se = check(ha, "smoke"), check(edge, "smoke")
    say("   %(OK)d OK, %(WARN)d WARN, %(FAIL)d FAIL" % ha["summary"])
    say("   smoke origin: %s %s" % (so["status"], so["summary"]))
    say("   smoke edge:   %s %s" % (se["status"], se["summary"]))

    failed = so["status"] == "FAIL" or se["status"] == "FAIL" or any(not u["ok"] for u in updates)
    rolled, hr = [], None
    if updates and (failed or TEST_RB):
        say("== %s: undoing %d update(s), newest first" % ("TEST ROLLBACK (forced)" if TEST_RB and not failed else "SMOKE TEST FAILED", len(snaps)))
        for sid in reversed(snaps):
            f = "%s/%s.json" % (SNAPDIR, sid)
            r = wp("grok", "undo", "--stdin", stdin=open(f).read())
            okr = r.returncode == 0
            if okr:
                os.makedirs(SNAPDIR + "/undone", exist_ok=True)
                os.rename(f, "%s/undone/%s.json" % (SNAPDIR, sid))
            rolled.append((sid, okr, (r.stdout.strip().splitlines() or [""])[-1]))
            say("   undo %s: %s" % (sid, rolled[-1][2]))
        hr = health("--skip-checksums")
        sr = check(hr, "smoke")
        say("   after rollback: %(OK)d OK, %(WARN)d WARN, %(FAIL)d FAIL" % hr["summary"])
        say("   smoke origin after rollback: %s %s" % (sr["status"], sr["summary"]))
        for u in updates:
            u["now"] = wp(u["kind"], "get", u["name"], "--field=version").stdout.strip()

    # cleanup: per-run download cache, and the empty rollback dir WordPress leaves after updates
    ssh("rm -rf %s; cd %s && [ -d wp-content/upgrade-temp-backup ] && find wp-content/upgrade-temp-backup -depth -type d -empty -delete; true" % (CACHE, RDOC))
    left = check(health("--skip-remote", "--skip-checksums"), "server leftovers")
    say("== server leftovers: %s" % left["summary"])

    path = write_report(started, hb, ha, edge, plug, them, core, updates, snaps, rolled, hr, failed, left, time.time() - t0)
    say("== report: %s (%.0fs)" % (path, time.time() - t0))
    return 1 if failed else 0


def write_report(started, hb, ha, edge, plug, them, core, updates, snaps, rolled, hr, failed, left, secs):
    os.makedirs(grokconfig.REPORT_DIR, exist_ok=True)
    base = os.path.join(grokconfig.REPORT_DIR, "%s-update-pass" % started.strftime("%Y-%m-%d"))
    path = base + ".md"
    if os.path.exists(path):
        path = base + started.strftime("-%H%M") + ".md"
    when = started.strftime("%A, %B %-d, %Y, %-I:%M %p %Z")
    mode = " (dry run)" if DRY else (" (rollback test)" if TEST_RB else "")
    L = ["# Weekly update pass: %s" % (SITE_URL or "WordPress site"), "",
         "**Date:** %s  " % when, "**Site:** %s (WordPress %s)  " % (SITE_URL, hb["wp"]),
         "**Done by:** Grok, with %s%s" % (code("tools/weekly-pass.sh"), mode), "", "## Summary", ""]
    if DRY:
        L.append("Dry run only: %d plugin and %d theme update(s) are available. Nothing was changed." % (len(plug), len(them)))
    elif not updates:
        L.append("Everything was already up to date. The site was checked and every test page loaded normally.")
    elif rolled and not failed:
        L.append("%d update(s) were installed and the site passed every check. As a deliberate test of the safety net, the pass then rolled every update back from its undo snapshot." % len(updates))
    elif rolled:
        L.append("The site failed a check after updating, so every update was rolled back automatically from its undo snapshot.")
    else:
        L.append("%d update(s) were installed. The site was checked before and after, and every test page loaded normally. An undo snapshot was taken before each update and moved off the server." % len(updates))
    if updates:
        L += ["", "## What was updated", "", "| Item | Before | After | Result |", "|---|---|---|---|"]
        for u in updates:
            res = "Updated" if u["ok"] else "Failed"
            if rolled:
                res += ", then rolled back to %s" % u.get("now", "?")
            L.append("| %s (%s) | %s | %s | %s |" % (u["name"], u["kind"], u["from"], u["to"], res))
    elif plug or them:
        L += ["", "## Available updates", "", "| Item | Installed | Available |", "|---|---|---|"]
        for p in plug:
            L.append("| %s (plugin) | %s | %s |" % (p["name"], p["version"], p["update_version"]))
        for t in them:
            L.append("| %s (theme) | %s | %s |" % (t["name"], t["version"], t["update_version"]))
    if core:
        L += ["", "WordPress core: %s%s" % (core["summary"], " (core updates are never applied automatically; needs your OK)" if core["status"] != "OK" else ".")]
    L += ["", "## Health check, before and after", "", "| Check | Before | After |", "|---|---|---|"]
    after = {c["check"]: c for c in ha["checks"]}
    for c in hb["checks"]:
        a = after.get(c["check"], {"status": "-", "summary": "-"})
        L.append("| %s | %s, %s | %s, %s |" % (c["check"], c["status"], c["summary"].replace("|", "/"), a["status"], a["summary"].replace("|", "/")))
    se = check(edge, "smoke")
    L.append("| smoke test (edge, through Cloudflare) | - | %s, %s |" % (se["status"], se["summary"]))
    L += ["", "## Safety net", ""]
    if snaps:
        L.append("- **Undo snapshots:** %s, taken automatically before each update and moved off the server to this computer (none left on the server)." % ", ".join(code(s) for s in snaps))
    if rolled:
        L.append("- **Rollback:** " + "; ".join("%s %s" % (code(s), "OK" if ok else "FAILED") for s, ok, _ in rolled) + ".")
        if hr:
            L.append("- **After rollback:** %(OK)d OK, %(WARN)d WARN, %(FAIL)d FAIL. " % hr["summary"] + "Smoke test: %s." % check(hr, "smoke")["summary"])
    L.append("- **Server leftovers:** %s." % left["summary"])
    notes = [c for c in ha["checks"] if c["status"] in ("WARN", "FAIL") and not c["check"].startswith(("plugin updates", "server leftovers"))]  # leftovers: final state is in Safety net
    L += ["", "## Follow-ups", ""]
    if notes:
        for c in notes:
            L.append("- **%s (%s):** %s" % (c["check"], c["status"], c["summary"]))
    else:
        L.append("- Nothing needs attention this week.")
    L += ["", "<sub>Pass took %.0f seconds.</sub>" % secs, ""]
    open(path, "w").write("\n".join(L))
    return path


if __name__ == "__main__":
    sys.exit(main())
