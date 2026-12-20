<?php
/**
 * Undo snapshots. before_run_command remembers the args; before_invoke:<cmd> (after
 * WP-CLI has validated them) saves a small JSON snapshot of exactly what the command
 * will change. Snapshots live in a capped dir outside the docroot
 * ($HOME/.wp-cli/grok-undo, mode 700, newest 10 kept, deleted after 7 days) and are
 * meant to be moved off the server by tools/undo-offload.sh; "wp grok undo --stdin"
 * restores one that lives on the box without writing it to the server.
 */
class Grok_Undo {
	const KEEP     = 10;
	const MAX_AGE  = 604800; // 7 days
	const WATCHED  = array(
		'option update', 'option delete', 'option patch', 'option add', 'option set-autoload',
		'plugin activate', 'plugin deactivate', 'plugin toggle', 'plugin update', 'plugin install', 'plugin delete', 'plugin uninstall',
		'theme activate', 'theme update', 'post update', 'post delete', 'post meta update', 'post meta delete', 'post meta add', 'search-replace',
	);
	public static $args     = array();
	public static $assoc    = array();
	public static $current  = null;
	public static $restoring = false;

	public static function dir() {
		$d = getenv( 'GROK_UNDO_DIR' );
		return $d ? rtrim( $d, '/' ) : Grok_Util::home() . '/.wp-cli/grok-undo';
	}

	public static function boot() {
		WP_CLI::add_hook( 'before_run_command', function ( $args, $assoc = array() ) {
			Grok_Undo::$args  = array_values( (array) $args );
			Grok_Undo::$assoc = (array) $assoc;
		} );
		foreach ( self::WATCHED as $cmd ) {
			WP_CLI::add_hook( "before_invoke:$cmd", function () use ( $cmd ) {
				Grok_Undo::before( $cmd );
			} );
			WP_CLI::add_hook( "after_invoke:$cmd", function () use ( $cmd ) {
				Grok_Undo::after( $cmd );
			} );
		}
	}

	private static function skip() {
		return self::$restoring || getenv( 'GROK_UNDO_SKIP' ) || Grok_ReadOnly::$active;
	}

	public static function before( $cmd ) {
		if ( self::skip() ) {
			return;
		}
		$a = self::$args;
		$o = self::$assoc;
		if ( isset( $o['dry-run'] ) ) {
			return;
		}
		try {
			$data = self::capture( $cmd, $a, $o );
		} catch ( \Throwable $e ) {
			Grok_Util::stderr( 'grok undo: could not snapshot (' . $e->getMessage() . '); continuing without one.' );
			return;
		}
		if ( null === $data ) {
			return;
		}
		$snap = array(
			'id'      => gmdate( 'Ymd-His' ) . '-' . substr( bin2hex( random_bytes( 3 ) ), 0, 4 ),
			'created' => gmdate( 'c' ),
			'site'    => get_option( 'home' ),
			'cmd'     => 'wp ' . implode( ' ', $a ) . self::assoc_str( $o ),
			'type'    => $cmd,
			'status'  => 'pending',
			'data'    => $data,
		);
		self::$current = $snap;
		self::save( $snap );
		static $hooked = false;
		if ( ! $hooked ) {
			$hooked = true;
			// Some commands (post update, post delete) exit() before after_invoke fires.
			register_shutdown_function( function () {
				if ( Grok_Undo::$current ) {
					Grok_Undo::$current['status'] = 'ended';
					Grok_Undo::save( Grok_Undo::$current );
				}
			} );
		}
		self::prune();
		Grok_Util::stderr( sprintf( 'Undo snapshot %s saved. Undo with: wp grok undo %s', $snap['id'], $snap['id'] ) );
	}

	public static function after( $cmd ) {
		if ( self::$current && self::$current['type'] === $cmd ) {
			self::$current['status'] = 'done';
			self::save( self::$current );
			self::$current = null;
		}
	}

	private static function assoc_str( $o ) {
		$s = '';
		foreach ( $o as $k => $v ) {
			$s .= true === $v ? " --$k" : " --$k=" . ( is_scalar( $v ) ? $v : json_encode( $v ) );
		}
		return $s;
	}

	public static function save( $snap ) {
		$d = self::dir();
		if ( ! is_dir( $d ) ) {
			mkdir( $d, 0700, true );
		}
		@chmod( $d, 0700 );
		$f = "$d/{$snap['id']}.json";
		file_put_contents( $f, json_encode( $snap, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) );
		@chmod( $f, 0600 );
	}

	public static function files() {
		$f = glob( self::dir() . '/*.json' ) ?: array();
		rsort( $f ); // ids sort by time
		return $f;
	}

	public static function prune() {
		$all = self::files();
		foreach ( $all as $i => $f ) {
			if ( $i >= self::KEEP || filemtime( $f ) < time() - self::MAX_AGE ) {
				@unlink( $f );
			}
		}
	}

	// ---------- capture ----------
	private static function capture( $cmd, $a, $o ) {
		global $wpdb;
		switch ( $cmd ) {
			case 'option update':
			case 'option delete':
			case 'option patch':
			case 'option add':
			case 'option set-autoload':
				$names = 'option delete' === $cmd ? array_slice( $a, 2 ) : array( $a[2] ?? '' );
				$rows  = array();
				foreach ( $names as $n ) {
					$row        = $wpdb->get_row( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $n ), ARRAY_A );
					$rows[ $n ] = $row ?: null;
				}
				return array( 'kind' => 'options', 'rows' => $rows );

			case 'plugin activate':
			case 'plugin deactivate':
			case 'plugin toggle':
				return array( 'kind' => 'active_plugins', 'active' => array_values( (array) get_option( 'active_plugins', array() ) ) );

			case 'plugin update':
			case 'plugin install':
			case 'plugin delete':
			case 'plugin uninstall':
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$all    = get_plugins();
				$want   = isset( $o['all'] ) ? null : array_slice( $a, 2 );
				$before = array();
				foreach ( $all as $file => $p ) {
					$slug = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file );
					if ( null === $want || in_array( $slug, $want, true ) ) {
						$before[ $slug ] = array( 'file' => $file, 'version' => $p['Version'], 'active' => is_plugin_active( $file ) );
					}
				}
				if ( ! $before && 'plugin install' === $cmd ) {
					$before = array_fill_keys( array_slice( $a, 2 ), null ); // fresh installs: undo = delete
				}
				return array( 'kind' => 'plugin_versions', 'plugins' => $before );

			case 'theme update':
				$want = isset( $o['all'] ) ? null : array_slice( $a, 2 );
				$tv   = array();
				foreach ( wp_get_themes() as $slug => $t ) {
					if ( null === $want || in_array( $slug, $want, true ) ) {
						$tv[ $slug ] = $t->get( 'Version' );
					}
				}
				return array( 'kind' => 'theme_versions', 'themes' => $tv );

			case 'theme activate':
				return array( 'kind' => 'theme', 'stylesheet' => get_option( 'stylesheet' ), 'template' => get_option( 'template' ) );

			case 'post update':
			case 'post delete':
				$ids = array_filter( array_slice( $a, 2 ), 'is_numeric' );
				return array( 'kind' => 'posts', 'posts' => self::post_rows( $ids ) );

			case 'post meta update':
			case 'post meta delete':
			case 'post meta add':
				return array( 'kind' => 'posts', 'posts' => self::post_rows( array( $a[3] ?? 0 ) ) );

			case 'search-replace':
				return self::capture_search_replace( $a, $o );
		}
		return null;
	}

	private static function post_rows( $ids ) {
		global $wpdb;
		$out = array();
		foreach ( $ids as $id ) {
			$id    = (int) $id;
			$out[ $id ] = array(
				'post'  => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ),
				'meta'  => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->postmeta} WHERE post_id = %d", $id ), ARRAY_A ),
				'terms' => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->term_relationships} WHERE object_id = %d", $id ), ARRAY_A ),
			);
		}
		return $out;
	}

	private static function capture_search_replace( $a, $o ) {
		global $wpdb;
		if ( isset( $o['regex'] ) ) {
			Grok_Util::stderr( 'grok undo: --regex search-replace is not snapshotted.' );
			return null;
		}
		$old    = $a[1] ?? '';
		$tables = array_slice( $a, 3 );
		if ( ! $tables ) {
			$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		} else {
			$exp = array();
			foreach ( $tables as $t ) {
				$exp = array_merge( $exp, false !== strpos( $t, '*' ) ? $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', str_replace( '*', '%', $t ) ) ) : array( $t ) );
			}
			$tables = $exp;
		}
		$skip  = isset( $o['skip-columns'] ) ? explode( ',', $o['skip-columns'] ) : array();
		$rows  = array();
		$bytes = 0;
		foreach ( $tables as $t ) {
			$cols = $wpdb->get_results( "SHOW COLUMNS FROM `$t`", ARRAY_A );
			$pk   = array();
			$text = array();
			foreach ( $cols as $c ) {
				if ( 'PRI' === $c['Key'] ) {
					$pk[] = $c['Field'];
				}
				if ( preg_match( '/char|text|blob|enum|set/i', $c['Type'] ) && ! in_array( $c['Field'], $skip, true ) ) {
					$text[] = $c['Field'];
				}
			}
			if ( ! $pk || ! $text ) {
				continue;
			}
			foreach ( $text as $col ) {
				$pkl = implode( ',', array_map( function ( $p ) { return "`$p`"; }, $pk ) );
				$res = $wpdb->get_results( $wpdb->prepare( "SELECT $pkl, `$col` AS v FROM `$t` WHERE BINARY `$col` LIKE BINARY %s", '%' . $wpdb->esc_like( $old ) . '%' ), ARRAY_A );
				foreach ( $res as $r ) {
					$v = $r['v'];
					unset( $r['v'] );
					$rows[] = array( 't' => $t, 'pk' => $r, 'c' => $col, 'v' => $v );
					$bytes += strlen( (string) $v );
				}
			}
		}
		if ( $bytes > 20 * 1024 * 1024 ) {
			Grok_Util::stderr( 'grok undo: search-replace would touch over 20 MB; snapshot skipped. Take a real backup first.' );
			return null;
		}
		return array( 'kind' => 'search_replace', 'old' => $old, 'new' => $a[2] ?? '', 'rows' => $rows );
	}

	// ---------- restore ----------
	public static function restore( $snap, $dry ) {
		global $wpdb;
		$d    = $snap['data'];
		$log  = array();
		self::$restoring = true;
		putenv( 'GROK_UNDO_SKIP=1' );
		switch ( $d['kind'] ) {
			case 'options':
				foreach ( $d['rows'] as $name => $row ) {
					$log[] = $row ? "restore option $name" : "delete option $name (did not exist before)";
					if ( $dry ) {
						continue;
					}
					if ( $row ) {
						$wpdb->replace( $wpdb->options, $row );
					} else {
						$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
					}
					wp_cache_delete( $name, 'options' );
				}
				if ( ! $dry ) {
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( 'notoptions', 'options' );
				}
				break;

			case 'active_plugins':
				if ( ! function_exists( 'activate_plugin' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$now  = (array) get_option( 'active_plugins', array() );
				$off  = array_diff( $now, $d['active'] );
				$on   = array_diff( $d['active'], $now );
				foreach ( $off as $p ) {
					$log[] = "deactivate $p";
				}
				foreach ( $on as $p ) {
					$log[] = "activate $p";
				}
				if ( ! $dry ) {
					if ( $off ) {
						deactivate_plugins( $off );
					}
					foreach ( $on as $p ) {
						$r = activate_plugin( $p );
						if ( is_wp_error( $r ) ) {
							WP_CLI::warning( "activate $p: " . $r->get_error_message() );
						}
					}
				}
				break;

			case 'plugin_versions':
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				wp_clean_plugins_cache( false );
				$all = get_plugins();
				$cur = array();
				foreach ( $all as $file => $p ) {
					$cur[ false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file ) ] = $p['Version'];
				}
				foreach ( $d['plugins'] as $slug => $info ) {
					if ( null === $info ) {
						$log[] = "delete $slug (was not installed before)";
						if ( ! $dry ) {
							WP_CLI::runcommand( "plugin deactivate $slug", array( 'exit_error' => false, 'launch' => true ) );
							WP_CLI::runcommand( "plugin delete $slug", array( 'exit_error' => false, 'launch' => true ) );
						}
						continue;
					}
					if ( ( $cur[ $slug ] ?? null ) !== $info['version'] ) {
						$log[] = "reinstall $slug {$info['version']} (now " . ( $cur[ $slug ] ?? 'missing' ) . ')';
						if ( ! $dry ) {
							WP_CLI::runcommand( sprintf( 'plugin install %s --version=%s --force', escapeshellarg( $slug ), escapeshellarg( $info['version'] ) ), array( 'exit_error' => false, 'launch' => true ) );
						}
					}
					if ( $info['active'] && ! $dry ) {
						activate_plugin( $info['file'] );
					}
				}
				break;

			case 'theme_versions':
				foreach ( $d['themes'] as $slug => $ver ) {
					$now = wp_get_theme( $slug )->get( 'Version' );
					if ( $now !== $ver ) {
						$log[] = "reinstall theme $slug $ver (now $now)";
						if ( ! $dry ) {
							WP_CLI::runcommand( sprintf( 'theme install %s --version=%s --force', escapeshellarg( $slug ), escapeshellarg( $ver ) ), array( 'exit_error' => false, 'launch' => true ) );
						}
					}
				}
				break;

			case 'theme':
				$log[] = "switch theme to {$d['stylesheet']}";
				if ( ! $dry ) {
					switch_theme( $d['stylesheet'] );
				}
				break;

			case 'posts':
				foreach ( $d['posts'] as $id => $p ) {
					if ( ! $p['post'] ) {
						$log[] = "delete post $id (did not exist before)";
						if ( ! $dry ) {
							wp_delete_post( $id, true );
						}
						continue;
					}
					$log[] = sprintf( 'restore post %d "%s" with %d meta rows', $id, $p['post']['post_title'], count( $p['meta'] ) );
					if ( $dry ) {
						continue;
					}
					$wpdb->replace( $wpdb->posts, $p['post'] );
					$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ) );
					foreach ( $p['meta'] as $m ) {
						$wpdb->insert( $wpdb->postmeta, $m );
					}
					$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $id ) );
					foreach ( $p['terms'] as $t ) {
						$wpdb->insert( $wpdb->term_relationships, $t );
					}
					clean_post_cache( $id );
				}
				break;

			case 'search_replace':
				$log[] = sprintf( 'restore %d column values changed by search-replace "%s" -> "%s"', count( $d['rows'] ), $d['old'], $d['new'] );
				if ( ! $dry ) {
					foreach ( $d['rows'] as $r ) {
						$wpdb->update( $r['t'], array( $r['c'] => $r['v'] ), $r['pk'] );
					}
					wp_cache_flush();
				}
				break;
		}
		return $log;
	}

	public static function command( $args, $assoc ) {
		$fmt = $assoc['format'] ?? 'table';
		if ( isset( $assoc['purge'] ) ) {
			$n = 0;
			foreach ( self::files() as $f ) {
				$n += (int) unlink( $f );
			}
			if ( is_dir( self::dir() ) && ! glob( self::dir() . '/*' ) ) {
				rmdir( self::dir() );
			}
			WP_CLI::success( "Deleted $n snapshot(s)." );
			return;
		}
		if ( isset( $assoc['list'] ) || ( ! $args && ! isset( $assoc['stdin'] ) ) ) {
			self::prune();
			$items = array();
			foreach ( self::files() as $f ) {
				$s       = json_decode( file_get_contents( $f ), true );
				$items[] = array(
					'id'      => $s['id'],
					'created' => $s['created'],
					'status'  => $s['status'],
					'size'    => Grok_Util::human_bytes( filesize( $f ) ),
					'command' => strlen( $s['cmd'] ) > 70 ? substr( $s['cmd'], 0, 67 ) . '...' : $s['cmd'],
				);
			}
			if ( ! $items ) {
				WP_CLI::log( 'No undo snapshots in ' . self::dir() );
				return;
			}
			WP_CLI\Utils\format_items( $fmt, $items, array( 'id', 'created', 'status', 'size', 'command' ) );
			return;
		}
		if ( isset( $assoc['stdin'] ) ) {
			$snap = json_decode( stream_get_contents( STDIN ), true );
			$file = null;
		} else {
			$id   = $args[0];
			$all  = self::files();
			$file = 'last' === $id ? ( $all[0] ?? null ) : self::dir() . "/$id.json";
			if ( ! $file || ! is_file( $file ) ) {
				WP_CLI::error( "No snapshot $id. Try: wp grok undo --list" );
			}
			$snap = json_decode( file_get_contents( $file ), true );
		}
		if ( ! is_array( $snap ) || empty( $snap['data'] ) ) {
			WP_CLI::error( 'Unreadable snapshot.' );
		}
		if ( ! empty( $snap['site'] ) && $snap['site'] !== get_option( 'home' ) ) {
			WP_CLI::error( "Snapshot is for {$snap['site']}, not " . get_option( 'home' ) . '.' );
		}
		$dry = isset( $assoc['dry-run'] );
		$log = self::restore( $snap, $dry );
		foreach ( $log as $l ) {
			WP_CLI::log( ( $dry ? '[dry-run] ' : '' ) . $l );
		}
		if ( $dry ) {
			return;
		}
		if ( $file && ! isset( $assoc['keep'] ) ) {
			unlink( $file );
		}
		WP_CLI::success( "Undid {$snap['id']}: {$snap['cmd']}" );
	}
}
