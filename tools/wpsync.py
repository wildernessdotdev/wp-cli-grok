#!/usr/bin/env python3
"""wpsync.py: diff and sync the local copy against the live site.

  wpsync.py diff                 show differences (read-only on both sides)
  wpsync.py sync                 show the sync plan (dry run, the default)
  wpsync.py sync --apply [--force]  push only the differences local -> live
                                 (refused if live changed since the last pull, unless --force)

Both sides are fingerprinted with "wp grok fingerprint" (plugins, themes, active theme,
key options, post/page content hashes with URLs normalised, file checksums under
wp-content/themes and wp-content/plugins). Every live write goes through WP-CLI, so the
grok undo hooks snapshot it (option update, post update, plugin activate...).
"""
import json, subprocess, sys, shlex, time

import grokconfig

REMOTE = grokconfig.REMOTE
RDOC = grokconfig.RDOC
SITE = grokconfig.SITE
LOCAL_URL, LIVE_URL = grokconfig.LOCAL_URL, grokconfig.LIVE_URL


def wpl(*args, stdin=None):
    return grokconfig.wpl(*args, stdin=stdin)


def wpr(*args, stdin=None):
    return grokconfig.wpr(*args, stdin=stdin)


def fp(side):
    r = (wpl if side == "local" else wpr)("grok", "fingerprint")
    if r.returncode:
        sys.exit("%s fingerprint failed: %s" % (side, r.stderr))
    return json.loads(r.stdout)


def diff(L, R):
    d = {"plugins": [], "plugin_state": [], "themes": [], "active_theme": None, "options": [], "counts": [], "posts_changed": [], "posts_new": [], "posts_live_only": [], "files": []}
    for f in sorted(set(L.get("plugins", {})) | set(R.get("plugins", {}))):
        l, r = L["plugins"].get(f), R["plugins"].get(f)
        if not l or not r or l["version"] != r["version"]:
            d["plugins"].append((f, l and l["version"], r and r["version"]))
        if l and r and l["active"] != r["active"]:
            d["plugin_state"].append((f, l["active"], r["active"]))
    for t in sorted(set(L.get("themes", {})) | set(R.get("themes", {}))):
        if L["themes"].get(t) != R["themes"].get(t):
            d["themes"].append((t, L["themes"].get(t), R["themes"].get(t)))
    if L["active_theme"] != R["active_theme"]:
        d["active_theme"] = (L["active_theme"], R["active_theme"])
    for k in sorted(set(L["options"]) | set(R["options"])):
        if k in ("template", "stylesheet"):
            continue
        if L["options"].get(k) != R["options"].get(k):
            d["options"].append((k, L["options"].get(k), R["options"].get(k)))
    for k in sorted(set(L["counts"]) | set(R["counts"])):
        if k.startswith("revision:") or k.startswith("customize_changeset"):
            continue
        if L["counts"].get(k) != R["counts"].get(k):
            d["counts"].append((k, L["counts"].get(k), R["counts"].get(k)))
    LP, RP = L.get("posts", {}), R.get("posts", {})
    for i, p in LP.items():
        if i not in RP:
            d["posts_new"].append((i, p))
        elif p["hash"] != RP[i]["hash"]:
            d["posts_changed"].append((i, p, RP[i]))
    for i, p in RP.items():
        if i not in LP:
            d["posts_live_only"].append((i, p))
    for kind in ("themes", "plugins"):
        lf, rf = L.get("files", {}).get(kind, {}), R.get("files", {}).get(kind, {})
        for comp in sorted(set(lf) | set(rf)):
            a, b = lf.get(comp), rf.get(comp)
            if a and b and a["sum"] == b["sum"]:
                continue
            af, bf = (a or {}).get("files", {}), (b or {}).get("files", {})
            changed = [p for p in af if p in bf and af[p] != bf[p]]
            added = [p for p in af if p not in bf]
            removed = [p for p in bf if p not in af]
            d["files"].append((kind, comp, changed, added, removed, bool(a), bool(b)))
    return d


def show(d):
    n = 0
    def h(t):
        print("\n" + t)
    if d["plugins"]:
        h("Plugins (local vs live versions):")
        for f, l, r in d["plugins"]:
            print("  %-45s local %-10s live %s" % (f, l or "-", r or "-")); n += 1
    if d["plugin_state"]:
        h("Plugin activation:")
        for f, l, r in d["plugin_state"]:
            print("  %-45s local %-8s live %s" % (f, "active" if l else "inactive", "active" if r else "inactive")); n += 1
    if d["themes"]:
        h("Themes:")
        for t, l, r in d["themes"]:
            print("  %-25s local %-8s live %s" % (t, l or "-", r or "-")); n += 1
    if d["active_theme"]:
        h("Active theme: local %s, live %s" % d["active_theme"]); n += 1
    if d["options"]:
        h("Options:")
        for k, l, r in d["options"]:
            print("  %-22s local %r\n  %-22s live  %r" % (k, l, "", r)); n += 1
    if d["counts"]:
        h("Post counts (type:status):")
        for k, l, r in d["counts"]:
            print("  %-30s local %-5s live %s" % (k, l, r))
    if d["posts_changed"]:
        h("Content changed (same ID):")
        for i, l, r in d["posts_changed"]:
            newer = "local newer" if l["modified_gmt"] > r["modified_gmt"] else ("live newer" if r["modified_gmt"] > l["modified_gmt"] else "same modified date")
            print("  #%-5s %-6s %-45s local %s / live %s (%s)" % (i, l["type"], l["title"][:45], l["modified_gmt"], r["modified_gmt"], newer)); n += 1
    if d["posts_new"]:
        h("Only on local:")
        for i, p in d["posts_new"]:
            print("  #%-5s %-6s %s (%s)" % (i, p["type"], p["title"], p["status"])); n += 1
    if d["posts_live_only"]:
        h("Only on live (sync never deletes these):")
        for i, p in d["posts_live_only"]:
            print("  #%-5s %-6s %s (%s)" % (i, p["type"], p["title"], p["status"]))
    if d["files"]:
        h("Files under wp-content:")
        for kind, comp, ch, add, rem, inl, inr in d["files"]:
            tag = "only local" if not inr else ("only live" if not inl else "%d changed, %d added, %d removed" % (len(ch), len(add), len(rem)))
            print("  %s/%s: %s" % (kind, comp, tag))
            for p in (ch + add)[:5]:
                print("      %s" % p)
            n += 1
    if not n:
        print("\nNo differences.")
    return n


def plan(d):
    """Local -> live actions. Each is (description, callable)."""
    acts = []
    for kind, comp, ch, add, rem, inl, inr in d["files"]:
        if not inl:
            continue  # only on live: never delete
        src = "%s/wp-content/%s/%s/" % (SITE, kind, comp)
        dst = "%s:%s/wp-content/%s/%s/" % (REMOTE, RDOC, kind, comp)
        acts.append(("rsync wp-content/%s/%s (%d changed, %d added, %d removed)" % (kind, comp, len(ch), len(add), len(rem)),
                     lambda s=src, t=dst: subprocess.run(["rsync", "-a", "--checksum", "--delete", s, t], capture_output=True, text=True)))
    for f, l, r in d["plugin_state"]:
        slug = f.split("/")[0]
        acts.append(("wp plugin %s %s" % ("activate" if l else "deactivate", slug), lambda s=slug, a=("activate" if l else "deactivate"): wpr("plugin", a, s)))
    for f, l, r in d["plugins"]:
        if l and not r:
            slug = f.split("/")[0]
            acts.append(("(new plugin %s is copied by rsync and left inactive)" % slug, None))
    if d["active_theme"]:
        acts.append(("wp theme activate %s" % d["active_theme"][0], lambda t=d["active_theme"][0]: wpr("theme", "activate", t)))
    for k, l, r in d["options"]:
        val = (l or "").replace("{{HOME}}", LIVE_URL)
        acts.append(("wp option update %s %r" % (k, val), lambda k=k, v=val: wpr("option", "update", k, v)))
    for i, l, r in d["posts_changed"]:
        if l["modified_gmt"] < r["modified_gmt"]:
            acts.append(("SKIP #%s %s: live copy is newer (edit conflict)" % (i, l["title"]), None))
            continue
        acts.append(("wp post update %s (%s \"%s\")" % (i, l["type"], l["title"]), lambda i=i: push_post(i, update=True)))
    for i, p in d["posts_new"]:
        acts.append(("wp post create (%s \"%s\", local #%s)" % (p["type"], p["title"], i), lambda i=i: push_post(i, update=False)))
    return acts


def push_post(pid, update):
    r = wpl("post", "get", str(pid), "--format=json")
    p = json.loads(r.stdout)
    content = p["post_content"].replace(LOCAL_URL, LIVE_URL)
    fields = ["--post_title=" + p["post_title"], "--post_status=" + p["post_status"], "--post_name=" + p["post_name"], "--post_excerpt=" + p["post_excerpt"]]
    if update:
        return wpr("post", "update", str(pid), "-", *fields, stdin=content)
    return wpr("post", "create", "-", "--post_type=" + p["post_type"], "--porcelain", *fields, stdin=content)


def main():
    if len(sys.argv) < 2 or sys.argv[1] not in ("diff", "sync"):
        sys.exit(__doc__)
    t0 = time.time()
    L, R = fp("local"), fp("live")
    d = diff(L, R)
    print("Local %s  vs  live %s  (fingerprints in %.1fs)" % (L["home"], R["home"], time.time() - t0))
    n = show(d)
    if sys.argv[1] == "diff" or not n:
        return
    apply = "--apply" in sys.argv
    if apply:
        import guard
        if guard.check("--force" in sys.argv):
            sys.exit(1)
    print("\nSync plan, local -> live (%s):" % ("APPLYING" if apply else "dry run; add --apply to write"))
    for desc, fn in plan(d):
        print("  - " + desc)
        if apply and fn:
            r = fn()
            out = (getattr(r, "stdout", "") + getattr(r, "stderr", "")).strip().splitlines()
            for line in out[-2:]:
                print("      " + line)
    if apply:
        purge = grokconfig.CACHE_PURGE or "true"
        grokconfig.ssh("cd %s && wp cache flush --quiet; %s 2>/dev/null; true" % (RDOC, purge))
        print("\nRe-checking...")
        d2 = diff(fp("local"), fp("live"))
        left = sum(len(v) if isinstance(v, list) else (1 if v else 0) for k, v in d2.items() if k not in ("counts", "posts_live_only"))
        print("Remaining differences after sync: %d" % left)
        import guard
        guard.record()
        if left:
            show(d2)


if __name__ == "__main__":
    main()
