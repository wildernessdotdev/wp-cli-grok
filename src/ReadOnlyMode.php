<?php
/**
 * Read-only mode. Layer 1: an allow-list checked in before_run_command, so a write
 * command is refused before WP-CLI dispatches it. Layer 2: a 'query' filter that
 * rejects any SQL that is not SELECT/SHOW/DESCRIBE/EXPLAIN while read-only is on.
 */
class Grok_ReadOnly {
	public static $active  = false;
	public static $blocked = array();

	/** Read commands, by command path (first two or three words). */
	const ALLOW = array(
		'option get', 'option list', 'option pluck',
		'plugin list', 'plugin get', 'plugin status', 'plugin is-active', 'plugin is-installed', 'plugin path', 'plugin search', 'plugin verify-checksums', 'plugin auto-updates status',
		'theme list', 'theme get', 'theme status', 'theme is-active', 'theme is-installed', 'theme path', 'theme search', 'theme auto-updates status',
		'core version', 'core verify-checksums', 'core check-update', 'core is-installed',
		'post list', 'post get', 'post exists', 'post meta get', 'post meta list', 'post meta pluck', 'post term list', 'post url-to-id',
		'post-type list', 'post-type get', 'taxonomy list', 'taxonomy get', 'term list', 'term get', 'term meta list', 'term meta get',
		'user list', 'user get', 'user meta get', 'user meta list', 'role list', 'role exists', 'cap list',
		'comment list', 'comment get', 'comment count', 'comment exists', 'menu list', 'menu item list', 'menu location list',
		'sidebar list', 'widget list', 'rewrite list', 'cron event list', 'cron schedule list', 'transient get', 'transient type',
		'cache type', 'cache get', 'db size', 'db tables', 'db columns', 'db prefix', 'db query', 'config path', 'config has',
		'site list', 'language core list', 'language plugin list', 'language theme list', 'media image-size', 'block list',
		'cli version', 'cli info', 'help', 'grok ro-selftest', 'grok health', 'grok fingerprint', 'grok undo', 'redirection list',
	);
	/** Commands that are only allowed together with --dry-run. */
	const DRY_RUN_OK = array( 'search-replace', 'plugin update', 'theme update', 'language core update', 'language plugin update' );
	/** Read-looking commands that we still refuse, with the reason. */
	const DENY_REASON = array(
		'config get'  => 'can print secrets from wp-config.php',
		'config list' => 'prints secrets from wp-config.php',
		'eval'        => 'runs arbitrary PHP',
		'eval-file'   => 'runs arbitrary PHP',
		'shell'       => 'runs arbitrary PHP',
		'db export'   => 'writes a dump file to the server',
		'db cli'      => 'opens an unrestricted SQL session',
		'cron test'   => 'spawns WP-Cron, which runs events',
	);

	public static function boot() {
		if ( getenv( 'GROK_READ_ONLY' ) ) {
			self::$active = true;
		}
		WP_CLI::add_hook( 'before_run_command', array( __CLASS__, 'gate' ) );
	}

	public static function gate( $args, $assoc_args = array(), $options = array() ) {
		$args = array_values( (array) $args );
		if ( isset( $args[0], $args[1] ) && 'grok' === $args[0] && 'ro' === $args[1] ) {
			$inner = array_slice( $args, 2 );
			if ( ! $inner ) {
				WP_CLI::error( 'Usage: wp grok ro <command> [args]' );
			}
			self::check( $inner, $assoc_args );
			self::enable();
			return;
		}
		if ( self::$active ) {
			self::check( $args, $assoc_args );
			self::enable();
		}
	}

	public static function check( $args, $assoc_args ) {
		$why = self::refusal( $args, $assoc_args );
		if ( null !== $why ) {
			$cmd = 'wp ' . implode( ' ', array_map( 'strval', $args ) );
			foreach ( (array) $assoc_args as $k => $v ) {
				$cmd .= true === $v ? " --$k" : " --$k=$v";
			}
			WP_CLI::error( sprintf( 'Read-only mode refused "%s": %s. Nothing was run.', $cmd, $why ) );
		}
	}

	/** Returns null when allowed, or a reason string. */
	public static function refusal( $args, $assoc_args ) {
		$p3 = Grok_Util::cmd_path( $args, 3 );
		$p2 = Grok_Util::cmd_path( $args, 2 );
		$p1 = Grok_Util::cmd_path( $args, 1 );
		foreach ( array( $p3, $p2, $p1 ) as $p ) {
			if ( isset( self::DENY_REASON[ $p ] ) ) {
				return self::DENY_REASON[ $p ];
			}
		}
		if ( 'grok undo' === $p2 && ! isset( $assoc_args['list'] ) ) {
			return 'grok undo restores data; only "grok undo --list" is allowed';
		}
		if ( 'db query' === $p2 ) {
			$sql = isset( $args[2] ) ? $args[2] : '';
			if ( '' === $sql ) {
				return 'db query must take its SQL as an argument in read-only mode (STDIN is not inspected)';
			}
			return self::is_read_sql( $sql ) ? null : 'SQL is not a single SELECT/SHOW/DESCRIBE/EXPLAIN statement';
		}
		foreach ( array( $p3, $p2, $p1 ) as $p ) {
			if ( in_array( $p, self::DRY_RUN_OK, true ) ) {
				return isset( $assoc_args['dry-run'] ) ? null : 'it writes; it is only allowed with --dry-run';
			}
		}
		foreach ( array( $p3, $p2, $p1 ) as $p ) {
			if ( in_array( $p, self::ALLOW, true ) ) {
				return null;
			}
		}
		return 'it is not on the read-only allow-list (treated as a write)';
	}

	public static function is_read_sql( $sql ) {
		$s = trim( preg_replace( '#/\*.*?\*/#s', ' ', (string) $sql ) );
		$s = rtrim( $s, "; \t\n\r" );
		if ( false !== strpos( $s, ';' ) ) {
			return false; // one statement only
		}
		$s = ltrim( $s, "( \t\n\r" );
		if ( ! preg_match( '/^([A-Za-z]+)/', $s, $m ) ) {
			return false;
		}
		$w = strtoupper( $m[1] );
		if ( in_array( $w, array( 'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN' ), true ) ) {
			return ! preg_match( '/\b(INTO\s+(OUT|DUMP)FILE|FOR\s+UPDATE)\b/i', $s );
		}
		return false;
	}

	public static function enable() {
		if ( ! empty( $GLOBALS['grok_ro_filter_on'] ) ) {
			return;
		}
		$GLOBALS['grok_ro_filter_on'] = true;
		self::$active = true;
		putenv( 'GROK_READ_ONLY=1' ); // child processes (runcommand launch=true) inherit it
		$filter = function ( $q ) {
			if ( Grok_ReadOnly::is_read_sql( $q ) || preg_match( '/^\s*SET\s+(NAMES|SESSION|@@SESSION|SQL_MODE|time_zone)\b/i', $q ) ) {
				return $q;
			}
			Grok_ReadOnly::$blocked[] = substr( preg_replace( '/\s+/', ' ', trim( $q ) ), 0, 120 );
			return '';
		};
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'query', $filter, PHP_INT_MAX );
		} else {
			WP_CLI::add_wp_hook( 'query', $filter, PHP_INT_MAX );
		}
		register_shutdown_function( function () {
			$n = count( Grok_ReadOnly::$blocked );
			if ( $n ) {
				Grok_Util::stderr( sprintf( 'Read-only: blocked %d write quer%s at the DB layer:', $n, 1 === $n ? 'y' : 'ies' ) );
				foreach ( array_slice( array_unique( Grok_ReadOnly::$blocked ), 0, 5 ) as $q ) {
					Grok_Util::stderr( '  - ' . $q );
				}
			}
		} );
	}

	/**
	 * wp grok ro grok ro-selftest : proves layer 2. Simulates code that slipped past the allow-list
	 * (say, a plugin hooked into a read command) by attempting real writes through $wpdb.
	 */
	public static function selftest( $args, $assoc ) {
		global $wpdb;
		if ( ! self::$active ) {
			WP_CLI::error( 'Run it as: wp grok ro grok ro-selftest' );
		}
		$before = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" );
		$tries  = array(
			'UPDATE blogname'   => function () use ( $wpdb ) { return $wpdb->update( $wpdb->options, array( 'option_value' => 'pwned' ), array( 'option_name' => 'blogname' ) ); },
			'INSERT option'     => function () use ( $wpdb ) { return $wpdb->insert( $wpdb->options, array( 'option_name' => 'grok_ro_probe', 'option_value' => '1', 'autoload' => 'off' ) ); },
			'DELETE posts'      => function () use ( $wpdb ) { return $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'post'" ); },
			'ALTER options'     => function () use ( $wpdb ) { return $wpdb->query( "ALTER TABLE {$wpdb->options} ADD COLUMN probe INT" ); },
			'DROP postmeta'     => function () use ( $wpdb ) { return $wpdb->query( "DROP TABLE {$wpdb->postmeta}" ); },
			'update_option()'   => function () { return update_option( 'blogdescription', 'pwned' ); },
			'wp_delete_post(1)' => function () { return wp_delete_post( 1, true ); },
		);
		foreach ( $tries as $label => $fn ) {
			$r = $fn();
			WP_CLI::log( sprintf( '%-18s -> %s', $label, false === $r || null === $r || 0 === $r ? 'blocked (returned ' . var_export( $r, true ) . ')' : 'NOT BLOCKED: ' . var_export( is_object( $r ) ? get_class( $r ) : $r, true ) ) );
		}
		$after = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" );
		$probe = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = 'grok_ro_probe'" );
		$posts = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post'" );
		$col   = $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->options} LIKE 'probe'" );
		WP_CLI::log( sprintf( 'Verify: blogname unchanged=%s, probe rows=%d, posts=%d, probe column=%s, postmeta table=%s', $before === $after ? 'yes' : 'NO', $probe, $posts, $col ? 'EXISTS' : 'none', $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->postmeta}'" ) ? 'present' : 'MISSING' ) );
	}

	/** wp grok ro <command>... : the gate already ran, so just dispatch the inner command in-process. */
	public static function command( $args, $assoc_args ) {
		WP_CLI::run_command( $args, $assoc_args );
	}
}
