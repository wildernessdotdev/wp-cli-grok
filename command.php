<?php
/**
 * wp-cli-grok: AI-safety add-ons for WP-CLI.
 *   wp grok health        one-screen read-only health check
 *   wp grok ro <cmd>      run a command in read-only mode (GROK_READ_ONLY=1 does it globally)
 *   wp grok undo          list / restore undo snapshots taken before write commands
 *   wp grok fingerprint   JSON fingerprint of a site, used by tools/wpsync.py for diff and sync
 */
if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}
if ( defined( 'GROK_CLI_LOADED' ) ) {
	return;
}
define( 'GROK_CLI_LOADED', '0.1.0-beta' );

require_once __DIR__ . '/src/Util.php';
require_once __DIR__ . '/src/ReadOnlyMode.php';
require_once __DIR__ . '/src/Undo.php';
require_once __DIR__ . '/src/Health.php';
require_once __DIR__ . '/src/Fingerprint.php';

Grok_ReadOnly::boot();
Grok_Undo::boot();

WP_CLI::add_command( 'grok health', array( 'Grok_Health', 'command' ), array(
	'shortdesc' => 'One-screen, read-only health check: updates, checksums, PHP errors, cron, autoload, DB size, HTTPS/cert, smoke test.',
	'synopsis'  => array(
		array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'table', 'options' => array( 'table', 'json' ) ),
		array( 'type' => 'flag', 'name' => 'edge', 'optional' => true, 'description' => 'Smoke test through the public edge (Cloudflare) instead of the origin.' ),
		array( 'type' => 'flag', 'name' => 'skip-checksums', 'optional' => true ),
		array( 'type' => 'flag', 'name' => 'skip-remote', 'optional' => true, 'description' => 'Skip wordpress.org update lookups.' ),
	),
) );
WP_CLI::add_command( 'grok ro', array( 'Grok_ReadOnly', 'command' ), array(
	'shortdesc' => 'Run a WP-CLI command in read-only mode. Writes are refused before they run, and DB writes are blocked as a second layer.',
	'longdesc'  => "## EXAMPLES\n\n    wp grok ro option get blogname\n    wp grok ro plugin list --format=json\n    GROK_READ_ONLY=1 wp plugin list   # global read-only for every command",
) );
WP_CLI::add_command( 'grok ro-selftest', array( 'Grok_ReadOnly', 'selftest' ), array(
	'shortdesc' => 'Prove the DB-layer block: attempts real writes through $wpdb while read-only mode is on.',
) );
WP_CLI::add_command( 'grok undo', array( 'Grok_Undo', 'command' ), array(
	'shortdesc' => 'List or restore undo snapshots taken automatically before write commands.',
	'synopsis'  => array(
		array( 'type' => 'positional', 'name' => 'id', 'optional' => true, 'description' => 'Snapshot id, or "last".' ),
		array( 'type' => 'flag', 'name' => 'list', 'optional' => true ),
		array( 'type' => 'flag', 'name' => 'stdin', 'optional' => true, 'description' => 'Read the snapshot JSON from STDIN (for snapshots kept off the server).' ),
		array( 'type' => 'flag', 'name' => 'dry-run', 'optional' => true ),
		array( 'type' => 'flag', 'name' => 'keep', 'optional' => true, 'description' => 'Keep the snapshot file after restoring.' ),
		array( 'type' => 'flag', 'name' => 'purge', 'optional' => true, 'description' => 'Delete every snapshot.' ),
		array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'table', 'options' => array( 'table', 'json' ) ),
	),
) );
WP_CLI::add_command( 'grok fingerprint', array( 'Grok_Fingerprint', 'command' ), array(
	'shortdesc' => 'Print a JSON fingerprint of the site (plugins, themes, key options, content hashes, file checksums).',
	'synopsis'  => array(
		array( 'type' => 'flag', 'name' => 'skip-files', 'optional' => true ),
	),
) );
