#!/usr/bin/env python3
"""guard.py: refuse to push when live changed since the last pull.

  guard.py record          save live's current fingerprint (pull.sh and successful pushes call this)
  guard.py check [--force] compare live now with the saved fingerprint; exit 1 and list changes if it moved

The fingerprint is "wp grok fingerprint": plugins/versions/activation, themes, active theme, key
options, post counts, per-post content hash AND modified date, max post_modified, and md5 of every
file under wp-content/themes and wp-content/plugins.
"""
import json, os, subprocess, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import wpsync

STATE = os.path.join(wpsync.grokconfig.STATE_DIR, "live-at-pull.json")


def live_fp():
    return wpsync.fp("live")


def record(fp=None):
    fp = fp or live_fp()
    with open(STATE, "w") as f:
        json.dump(fp, f)
    print("guard: recorded live fingerprint (%d posts, %d plugins, generated %s)" % (len(fp.get("posts", {})), len(fp.get("plugins", {})), fp["generated"]), file=sys.stderr)


def changes(old, new):
    d = wpsync.diff(new, old)  # "local" = live now, "live" = live at pull
    out = []
    for f, now, then in d["plugins"]:
        out.append("plugin %s: %s at pull, %s now" % (f, then or "absent", now or "absent"))
    for f, now, then in d["plugin_state"]:
        out.append("plugin %s: %s at pull, %s now" % (f, "active" if then else "inactive", "active" if now else "inactive"))
    for t, now, then in d["themes"]:
        out.append("theme %s: %s at pull, %s now" % (t, then or "absent", now or "absent"))
    if d["active_theme"]:
        out.append("active theme: %s at pull, %s now" % (d["active_theme"][1], d["active_theme"][0]))
    for k, now, then in d["options"]:
        out.append("option %s: %r at pull, %r now" % (k, then, now))
    for k, now, then in d["counts"]:
        out.append("count %s: %s at pull, %s now" % (k, then, now))
    for i, now, then in d["posts_changed"]:
        out.append("post #%s \"%s\" content changed (modified %s)" % (i, now["title"], now["modified_gmt"]))
    for i, p in d["posts_new"]:
        out.append("post #%s \"%s\" created on live after the pull" % (i, p["title"]))
    for i, p in d["posts_live_only"]:
        out.append("post #%s \"%s\" deleted on live after the pull" % (i, p["title"]))
    oldp, newp = old.get("posts", {}), new.get("posts", {})
    for i in set(oldp) & set(newp):
        if oldp[i]["hash"] == newp[i]["hash"] and oldp[i]["modified_gmt"] != newp[i]["modified_gmt"]:
            out.append("post #%s \"%s\" re-saved on live (modified %s -> %s)" % (i, newp[i]["title"], oldp[i]["modified_gmt"], newp[i]["modified_gmt"]))
    for kind, comp, ch, add, rem, in_now, in_then in d["files"]:
        out.append("files %s/%s: %d changed, %d added, %d removed since pull%s" % (kind, comp, len(ch), len(add), len(rem), "" if in_now and in_then else (" (new)" if in_now else " (gone)")))
    return out


def check(force=False):
    if not os.path.exists(STATE):
        print("guard: no fingerprint from a pull on record (run tools/pull.sh first).", file=sys.stderr)
        if not force:
            return 1
    else:
        old = json.load(open(STATE))
        ch = changes(old, live_fp())
        if not ch:
            print("guard: live is unchanged since the last pull (%s). OK to push." % old["generated"], file=sys.stderr)
            return 0
        print("guard: LIVE CHANGED since the last pull (%s):" % old["generated"], file=sys.stderr)
        for c in ch:
            print("   - " + c, file=sys.stderr)
        if not force:
            print("guard: refusing to push. Pull again (tools/pull.sh) or re-run with --force to overwrite these live changes.", file=sys.stderr)
            return 1
    print("\n" + "!" * 72 + "\n!!  --force: pushing anyway. Live changes listed above WILL BE OVERWRITTEN.  !!\n" + "!" * 72 + "\n", file=sys.stderr)
    return 0


if __name__ == "__main__":
    if len(sys.argv) < 2 or sys.argv[1] not in ("record", "check"):
        sys.exit(__doc__)
    if sys.argv[1] == "record":
        record()
    else:
        sys.exit(check("--force" in sys.argv))
