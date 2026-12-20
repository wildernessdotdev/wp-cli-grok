# wp-cli-grok

**Beta.** The read-only commands (`wp grok health`, read commands run through `wp grok ro`, and `wp grok fingerprint`) have been run on 6 WordPress sites on SpinupWP hosting, and every command completed successfully. Write commands, undo restores, and the local copy push and sync tools have been tested on only one of those sites and on local test copies, not on the other five. Commands, output and file locations may change, and they have not been tried on hosts other than SpinupWP yet. Try them on a staging copy before you use them on a site you care about.

WP-CLI add-on commands that make it safer for an AI assistant, or a person, to work on a WordPress site from the command line. This is an add-on, not a fork of WP-CLI.

| Command | What it does |
|---|---|
| `wp grok health` | One read-only screen: updates, checksums, PHP errors, cron, autoloaded options, database, HTTPS and certificates, a smoke test, and leftover files on the server. |
| `wp grok ro <command>` | Runs a WP-CLI command in read-only mode. Writes are refused before they run, and a second layer blocks database writes. |
| `wp grok ro-selftest` | Proves the database layer by trying real writes and showing that they fail. Run it as `wp grok ro grok ro-selftest`. |
| `wp grok undo` | Lists or restores small snapshots saved automatically before certain write commands. |
| `wp grok fingerprint` | Prints a JSON fingerprint of the site, used by `tools/wpsync.py` to diff and sync two copies. |

The `tools/` folder adds a local copy workflow: pull live down, push local up with an atomic database swap and automatic rollback, a push guard that refuses to overwrite live changes made since the last pull, diff and sync, a weekly update pass with automatic undo, and a way to move undo snapshots off the server.

## Requirements

- WP-CLI 2.x or newer (tested with WP-CLI 3.0).
- PHP 8.1 or newer for the command line.
- WordPress that WP-CLI can boot.
- For `tools/`: bash, Python 3, rsync, SSH access to the live server, and a local WordPress copy with its own database.
- `curl` and the PHP curl extension, used by the health smoke test.

The package is loaded only by WP-CLI. It does not run on normal web requests.

## Install the WP-CLI commands

Clone this repository somewhere outside the web root, for example in the site user's home directory:

```bash
git clone https://github.com/wildernessdotdev/wp-cli-grok.git ~/.wp-cli/grok
```

Then load it from the WP-CLI config for that user. Create or edit `~/.wp-cli/config.yml`:

```yaml
require:
  - grok/command.php
```

Check that the commands are there:

```bash
wp help grok
wp grok health --skip-remote --skip-checksums
```

To try it once without installing it:

```bash
wp --require=/path/to/wp-cli-grok/command.php grok health
```

To remove it, delete the `require` line and the cloned directory.

`wp package install` can also load a local path, but it pulls in Composer and is not needed.

## wp grok health

Read-only. Update checks call the api.wordpress.org JSON APIs directly, so WordPress update transients are not written.

```bash
wp grok health
wp grok health --format=json
wp grok health --edge
wp grok health --skip-remote --skip-checksums
```

- Default output is a table. `--format=json` is easier for scripts.
- The smoke test requests the home page, the latest post, a URL that should 404, and wp-login.php, and reports status codes and timings. By default it goes to the origin on the same server. `--edge` requests the public site URL instead.
- PHP errors from the last 24 hours are read from `SPINUPWP_LOG_PATH` if that environment variable is set, `wp-content/debug.log`, `~/logs/nginx/error.log`, and the PHP `error_log` path.
- Leftover checks look for database dumps and archives in the home directory, the WordPress root, `wp-content` and uploads, plus `.maintenance`, `~/.studio-sync`, and `wp-content/upgrade-temp-backup`.

## wp grok ro

```bash
wp grok ro option get blogname
wp grok ro plugin update --all --dry-run
GROK_READ_ONLY=1 wp option get blogname
wp grok ro grok ro-selftest
```

Two layers:

1. An allow-list checked before the command runs. Commands that are not on it are refused. A few read-looking commands are refused too: `config get`, `config list`, `eval`, `eval-file`, `shell`, `db export`, `db cli` and `cron test`. `db query` is allowed only for one `SELECT`, `SHOW`, `DESCRIBE` or `EXPLAIN` statement. `search-replace` and plugin or theme updates are allowed only with `--dry-run`.
2. A database filter that turns other SQL into a no-op and lists what it blocked on standard error.

`GROK_READ_ONLY=1` turns read-only mode on for every WP-CLI command in that shell.

Read-only mode is a safety net, not a security boundary. Someone who can run arbitrary shell commands can bypass WP-CLI.

## wp grok undo

Before these commands run, a small JSON snapshot of what they are about to change is saved: `option update/delete/patch/add/set-autoload`, `plugin activate/deactivate/toggle/update/install/delete/uninstall`, `theme activate`, `theme update`, `post update/delete`, `post meta update/delete/add`, and `search-replace`.

```bash
wp grok undo --list
wp grok undo last
wp grok undo <id> --dry-run
wp grok undo --stdin < snapshot.json
wp grok undo --purge
GROK_UNDO_SKIP=1 wp option update blogname "New tagline"
```

Snapshots are stored in `~/.wp-cli/grok-undo`, outside the web root, with directory mode 700. The newest 10 are kept, and snapshots older than 7 days are deleted. A successful restore deletes its snapshot unless you pass `--keep`. Set `GROK_UNDO_DIR` to store them somewhere else.

Limits:

- Undo of a plugin update reinstalls the previous version from wordpress.org. It does not roll back database changes that the plugin made itself.
- Undoing `post delete --force` restores the post, its meta and its terms, but not its comments.
- `search-replace` snapshots are skipped when the change would be over 20 MB, and for `--regex`.
- Snapshots can contain post content and option values. Treat them as private, and move them off the server if you do not want them stored there. `tools/undo-offload.sh` does that.

## wp grok fingerprint

```bash
wp grok fingerprint
wp grok fingerprint --skip-files
```

The JSON includes plugins, themes, the active theme, key options, post counts, content hashes with site URLs normalized, and md5 sums of files under themes and plugins. It does not include user accounts or passwords.

## Local copy tools

Copy the example config and edit it. Do not commit `tools/grok.env`.

```bash
cp tools/grok.env.example tools/grok.env
```

Set:

- `GROK_REMOTE`: SSH target, such as `user@example-host`
- `GROK_REMOTE_DOCROOT`: WordPress directory on the server
- `GROK_LIVE_URL`: public URL of the live site
- `GROK_LOCAL_PATH`: directory of the local copy
- `GROK_LOCAL_URL`: URL of the local copy

The local database must already be running. The first pull creates `wp-config.php` in the local copy if it is missing, using the local database settings in `grok.env`.

| Tool | What it does |
|---|---|
| `tools/pull.sh [--dry-run] [--files-only\| --db-only]` | Copies live down to local. The database streams over SSH, so no dump is written on the server. `wp-config.php` is not copied. |
| `tools/push.sh --dry-run\| --yes` | Copies local up to live. Files: `wp-content/themes`, `plugins` and `uploads` only. Database: tables except users and usermeta are loaded into staging tables and swapped in with one `RENAME TABLE`. A smoke test rolls the swap back if it fails. |
| `tools/guard.py record\| check` | Records the live fingerprint after a pull, and refuses a push if live changed since then. `--force` overrides with a warning. |
| `tools/wpsync.py diff` | Shows differences between local and live. Read-only. |
| `tools/wpsync.py sync [--apply] [--force]` | Plans, or with `--apply` pushes, only the differences. It never deletes content that exists only on live. The default is a dry run. |
| `tools/weekly-pass.sh [--dry-run\| --test-rollback]` | Health check, dry run, plugin and theme updates with an undo snapshot for each, health check again, smoke tests, and automatic undo if a smoke test fails. Writes a report under the state directory. Core updates are reported, not applied. |
| `tools/wpr <wp args>` | Runs WP-CLI on live over SSH, then moves any undo snapshot off the server. |
| `tools/undo-offload.sh [--restore <id>]` | Moves snapshots off the server, or restores one from this computer through `--stdin`. |

Push and sync need the `wp grok` commands installed on the live server, because they use `wp grok health`, `wp grok fingerprint` and undo snapshots.

```bash
bash tools/pull.sh --dry-run
bash tools/pull.sh
python3 tools/wpsync.py diff
bash tools/push.sh --dry-run
bash tools/weekly-pass.sh --dry-run
```

The scripts in `tools/` are committed without the executable bit. Run the shell scripts with `bash` and the Python scripts with `python3`, as above, or make them executable yourself with `chmod +x tools/*.sh tools/*.py tools/wpr`. `tools/pull.sh` and `tools/push.sh` use `bc` only to print how long they took, so install `bc` if you want that timing line.

A real push needs `--yes`. Start with dry runs.

## Known limitations

- Beta. The read-only commands have been run on 6 SpinupWP sites with WP-CLI 3 and PHP 8.5 on the command line. Write commands, undo restores, and push and sync have been tested on only one of them.
- Read-only mode only covers commands run through WP-CLI.
- Undo covers the commands listed above, not every write. It does not snapshot `post create`, menus, widgets, users, terms or comments.
- The local copy tools assume SSH and rsync, a single site (not multisite), and the same table prefix on local and live.
- The smoke test judges a few URLs. A page can return 200 and still be wrong.
- Health log paths match common layouts, including SpinupWP. Other hosts may report that no error log was readable.
- No automated test suite is included yet.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
