<?php
/** wp grok health: read-only. Uses wordpress.org APIs directly instead of wp_version_check(), which writes transients. */
class Grok_Health {
	private $checks = array();

	/** home_url() follows is_ssl(), which is false under CLI, so build URLs from the stored option's scheme. */
	public static function u( $url ) {
		$scheme = wp_parse_url( get_option( 'home' ), PHP_URL_SCHEME );
		return set_url_scheme( $url, $scheme ? $scheme : 'http' );
	}

	private function add( $check, $status, $summary, $details = array() ) {
		$this->checks[] = array( 'check' => $check, 'status' => $status, 'summary' => $summary, 'details' => $details );
	}

	public static function command( $args, $assoc ) {
		$h  = new self();
		$t0 = microtime( true );
		foreach ( array( 'core', 'plugins', 'themes', 'checksums', 'php_errors', 'cron', 'autoload', 'db', 'https', 'smoke', 'leftovers' ) as $m ) {
			if ( 'checksums' === $m && isset( $assoc['skip-checksums'] ) ) {
				continue;
			}
			if ( in_array( $m, array( 'core', 'plugins', 'themes' ), true ) && isset( $assoc['skip-remote'] ) ) {
				continue;
			}
			try {
				$h->$m( $assoc );
			} catch ( \Throwable $e ) {
				$h->add( $m, 'FAIL', 'check crashed: ' . $e->getMessage() );
			}
		}
		$count = array( 'OK' => 0, 'WARN' => 0, 'FAIL' => 0, 'INFO' => 0 );
		foreach ( $h->checks as $c ) {
			$count[ $c['status'] ]++;
		}
		$out = array(
			'site'        => get_option( 'home' ),
			'generated'   => gmdate( 'c' ),
			'wp'          => get_bloginfo( 'version' ),
			'php_cli'     => PHP_VERSION,
			'duration_ms' => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			'summary'     => $count,
			'checks'      => $h->checks,
		);
		if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
			WP_CLI::line( json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI::line( sprintf( 'Health: %s  (WP %s, PHP CLI %s, %d ms)', $out['site'], $out['wp'], PHP_VERSION, $out['duration_ms'] ) );
		$rows = array_map( function ( $c ) {
			return array( 'check' => $c['check'], 'status' => $c['status'], 'summary' => $c['summary'] );
		}, $h->checks );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'status', 'summary' ) );
		foreach ( $h->checks as $c ) {
			if ( in_array( $c['status'], array( 'WARN', 'FAIL' ), true ) && $c['details'] ) {
				WP_CLI::line( "  {$c['check']}:" );
				foreach ( array_slice( (array) $c['details'], 0, 6 ) as $k => $d ) {
					WP_CLI::line( '    - ' . ( is_string( $k ) ? "$k: " : '' ) . ( is_scalar( $d ) ? $d : json_encode( $d, JSON_UNESCAPED_SLASHES ) ) );
				}
			}
		}
		WP_CLI::line( sprintf( 'Summary: %d OK, %d WARN, %d FAIL', $count['OK'] + $count['INFO'], $count['WARN'], $count['FAIL'] ) );
	}

	private function get_json( $url ) {
		$r = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return null;
		}
		return json_decode( wp_remote_retrieve_body( $r ), true );
	}

	private function core() {
		$v = get_bloginfo( 'version' );
		$j = $this->get_json( 'https://api.wordpress.org/core/version-check/1.7/?version=' . rawurlencode( $v ) . '&php=' . PHP_VERSION . '&locale=en_US' );
		if ( ! $j || empty( $j['offers'][0]['current'] ) ) {
			return $this->add( 'core update', 'WARN', "WordPress $v; could not reach api.wordpress.org" );
		}
		$latest = $j['offers'][0]['current'];
		version_compare( $v, $latest, '<' )
			? $this->add( 'core update', 'WARN', "WordPress $v, $latest available", array( "$v -> $latest" ) )
			: $this->add( 'core update', 'OK', "WordPress $v is current" );
	}

	private function plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		$off = array();
		foreach ( get_plugins() as $file => $p ) {
			$slug = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file );
			$j    = $this->get_json( 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=' . rawurlencode( $slug ) . '&request[fields][sections]=0' );
			if ( ! $j || empty( $j['version'] ) ) {
				$off[] = $slug;
				continue;
			}
			if ( version_compare( $p['Version'], $j['version'], '<' ) ) {
				$out[] = "$slug {$p['Version']} -> {$j['version']}";
			}
		}
		$note = $off ? ' (not on wordpress.org: ' . implode( ', ', $off ) . ')' : '';
		$out
			? $this->add( 'plugin updates', 'WARN', count( $out ) . ' update(s) available' . $note, $out )
			: $this->add( 'plugin updates', 'OK', 'all ' . count( get_plugins() ) . ' plugins current' . $note );
	}

	private function themes() {
		$out = array();
		foreach ( wp_get_themes() as $slug => $t ) {
			$j = $this->get_json( 'https://api.wordpress.org/themes/info/1.2/?action=theme_information&request[slug]=' . rawurlencode( $slug ) . '&request[fields][sections]=0' );
			if ( $j && ! empty( $j['version'] ) && version_compare( $t->get( 'Version' ), $j['version'], '<' ) ) {
				$out[] = "$slug {$t->get('Version')} -> {$j['version']}";
			}
		}
		$out
			? $this->add( 'theme updates', 'WARN', count( $out ) . ' update(s) available', $out )
			: $this->add( 'theme updates', 'OK', 'themes current (active: ' . get_stylesheet() . ')' );
	}

	private function checksums() {
		$o = array( 'return' => 'all', 'exit_error' => false, 'launch' => true );
		$c = WP_CLI::runcommand( 'core verify-checksums', $o );
		0 === $c->return_code
			? $this->add( 'core checksums', 'OK', 'core files match wordpress.org' )
			: $this->add( 'core checksums', 'FAIL', 'core files differ', array_slice( explode( "\n", trim( $c->stderr . "\n" . $c->stdout ) ), 0, 6 ) );
		$p    = WP_CLI::runcommand( 'plugin verify-checksums --all --format=json', $o );
		$bad  = json_decode( trim( $p->stdout ), true ) ?: array();
		$skip = preg_match_all( "/Could not retrieve the checksums for version [^ ]+ of plugin ([a-z0-9\-]+)/i", $p->stderr, $mm ) ? $mm[1] : array();
		$byp  = array();
		foreach ( $bad as $b ) {
			$byp[ $b['plugin_name'] ][] = $b['file'] . ' (' . $b['message'] . ')';
		}
		$note = $skip ? ' (no checksums published for: ' . implode( ', ', array_unique( $skip ) ) . ')' : '';
		$byp
			? $this->add( 'plugin checksums', 'FAIL', count( $byp ) . ' plugin(s) with modified files' . $note, array_map( function ( $v ) { return implode( '; ', array_slice( $v, 0, 3 ) ); }, $byp ) )
			: $this->add( 'plugin checksums', 'OK', 'plugin files match wordpress.org' . $note );
	}

	private function php_errors() {
		$cands = array_filter( array_unique( array(
			getenv( 'SPINUPWP_LOG_PATH' ) ?: null,
			WP_CONTENT_DIR . '/debug.log',
			Grok_Util::home() . '/logs/nginx/error.log',
			ini_get( 'error_log' ) ?: null,
		) ) );
		$since  = time() - DAY_IN_SECONDS;
		$levels = array();
		$recent = array();
		$read   = array();
		$seen   = array();
		foreach ( $cands as $f ) {
			if ( ! @is_readable( $f ) || ! is_file( $f ) ) {
				continue;
			}
			$read[] = str_replace( Grok_Util::home(), '~', $f );
			$size   = filesize( $f );
			$fh     = fopen( $f, 'r' );
			fseek( $fh, max( 0, $size - 524288 ) );
			$buf = stream_get_contents( $fh );
			fclose( $fh );
			foreach ( explode( "\n", $buf ) as $line ) {
				if ( ! preg_match( '/PHP (Fatal error|Parse error|Warning|Notice|Deprecated)/', $line, $m ) ) {
					continue;
				}
				$ts = null;
				if ( preg_match( '/^\[(\d{2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2}[^\]]*)\]/', $line, $t ) || preg_match( '/^(\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2})/', $line, $t ) ) {
					$ts = strtotime( $t[1] );
				}
				if ( $ts && $ts < $since ) {
					continue;
				}
				$levels[ $m[1] ] = ( $levels[ $m[1] ] ?? 0 ) + 1;
				$recent[]        = substr( preg_replace( '/\s+/', ' ', $line ), 0, 200 );
			}
		}
		if ( ! $read ) {
			return $this->add( 'php errors (24h)', 'INFO', 'no readable PHP/nginx error log found' );
		}
		$sum = array();
		foreach ( $levels as $k => $v ) {
			$sum[] = "$v $k";
		}
		$status = isset( $levels['Fatal error'] ) || isset( $levels['Parse error'] ) ? 'FAIL' : ( $levels ? 'WARN' : 'OK' );
		$this->add( 'php errors (24h)', $status, ( $sum ? implode( ', ', $sum ) : 'none' ) . ' in ' . implode( ', ', $read ), array_slice( array_reverse( array_unique( $recent ) ), 0, 3 ) );
	}

	private function cron() {
		$crons = _get_cron_array() ?: array();
		$now   = time();
		$n     = 0;
		$late  = array();
		foreach ( $crons as $ts => $hooks ) {
			foreach ( $hooks as $hook => $evs ) {
				$n += count( $evs );
				if ( $ts < $now - 600 ) {
					$late[] = sprintf( '%s overdue by %s', $hook, human_time_diff( $ts, $now ) );
				}
			}
		}
		$mode   = ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'system cron' : 'WP-Cron on page loads';
		$oldest = $crons ? min( array_keys( $crons ) ) : $now;
		$status = ! $late ? 'OK' : ( $oldest < $now - DAY_IN_SECONDS ? 'FAIL' : 'WARN' );
		$this->add( 'cron', $status, "$n events, " . count( $late ) . " overdue >10 min ($mode)", $late );
	}

	private function autoload() {
		global $wpdb;
		$vals = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		$in   = "'" . implode( "','", array_map( 'esc_sql', $vals ) ) . "'";
		$tot  = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ($in)" );
		$cnt  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload IN ($in)" );
		$top  = $wpdb->get_results( "SELECT option_name, LENGTH(option_value) l FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY l DESC LIMIT 3", ARRAY_A );
		$det  = array_map( function ( $r ) { return $r['option_name'] . ' ' . Grok_Util::human_bytes( $r['l'] ); }, $top );
		$status = $tot > 2 * MB_IN_BYTES ? 'FAIL' : ( $tot > 800 * KB_IN_BYTES ? 'WARN' : 'OK' );
		$this->add( 'autoloaded options', $status, Grok_Util::human_bytes( $tot ) . " in $cnt options (largest: " . ( $det[0] ?? '-' ) . ')', $det );
	}

	private function db() {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(data_length+index_length) s, COUNT(*) n FROM information_schema.TABLES WHERE table_schema = %s', DB_NAME ), ARRAY_A );
		$v = $wpdb->get_var( 'SELECT VERSION()' );
		$foreign = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE table_schema = %s AND table_name NOT LIKE %s', DB_NAME, $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$this->add( 'database', $foreign ? 'WARN' : 'OK', sprintf( '%s in %d tables, MySQL %s%s', Grok_Util::human_bytes( (float) $r['s'] ), $r['n'], $v, $foreign ? ", $foreign table(s) without prefix {$wpdb->prefix}" : '' ) );
	}

	private function cert_days( $host, $connect ) {
		$ctx = stream_context_create( array( 'ssl' => array( 'capture_peer_cert' => true, 'peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => false, 'verify_peer_name' => false ) ) );
		$s   = @stream_socket_client( "ssl://$connect:443", $en, $es, 8, STREAM_CLIENT_CONNECT, $ctx );
		if ( ! $s ) {
			return null;
		}
		$p = stream_context_get_params( $s );
		$c = openssl_x509_parse( $p['options']['ssl']['peer_certificate'] );
		fclose( $s );
		return array( 'days' => (int) floor( ( $c['validTo_time_t'] - time() ) / DAY_IN_SECONDS ), 'issuer' => $c['issuer']['O'] ?? ( $c['issuer']['CN'] ?? '?' ) );
	}

	private function https() {
		$home = get_option( 'home' );
		$host = wp_parse_url( $home, PHP_URL_HOST );
		$https = 0 === strpos( $home, 'https://' ) && 0 === strpos( get_option( 'siteurl' ), 'https://' );
		$edge   = $this->cert_days( $host, $host );
		$origin = $this->cert_days( $host, '127.0.0.1' );
		$parts  = array( $https ? 'home/siteurl use https' : 'home/siteurl NOT https' );
		$min    = PHP_INT_MAX;
		foreach ( array( 'edge' => $edge, 'origin' => $origin ) as $k => $c ) {
			if ( $c ) {
				$parts[] = "$k cert {$c['days']}d ({$c['issuer']})";
				$min     = min( $min, $c['days'] );
			} else {
				$parts[] = "$k cert unreachable";
			}
		}
		$status = ! $https || $min < 7 ? 'FAIL' : ( $min < 21 ? 'WARN' : 'OK' );
		if ( 'local' === wp_get_environment_type() ) {
			$status = 'INFO'; // a local copy is expected to be plain http
		}
		$this->add( 'https / cert', $status, implode( ', ', $parts ) );
	}

	/** Backups, dumps and tool debris that should not be left on the server. */
	private function leftovers() {
		$home  = Grok_Util::home();
		$found = array();
		$globs = array( "$home/*.{sql,gz,zip,tar,tgz,bak}", ABSPATH . '*.{sql,gz,zip,tar,tgz,bak}', WP_CONTENT_DIR . '/*.{sql,gz,zip,tar,tgz,bak}', WP_CONTENT_DIR . '/uploads/*.{sql,gz,zip,tar,tgz}' );
		foreach ( $globs as $g ) {
			foreach ( glob( $g, GLOB_BRACE ) ?: array() as $f ) {
				$found[] = str_replace( $home, '~', $f ) . ' (' . Grok_Util::human_bytes( filesize( $f ) ) . ')';
			}
		}
		foreach ( array( ABSPATH . '.maintenance', "$home/.studio-sync" ) as $f ) {
			if ( file_exists( $f ) ) {
				$found[] = str_replace( $home, '~', $f );
			}
		}
		$tb = WP_CONTENT_DIR . '/upgrade-temp-backup';
		if ( is_dir( $tb ) ) {
			$n = count( glob( "$tb/*/*" ) ?: array() );
			$found[] = str_replace( $home, '~', $tb ) . ( $n ? " ($n rollback copies)" : ' (empty)' );
		}
		$snaps = count( Grok_Undo::files() );
		$sum   = $found ? count( $found ) . ' item(s): ' . implode( ', ', array_slice( $found, 0, 3 ) ) : 'none';
		$this->add( 'server leftovers', $found ? 'WARN' : 'OK', $sum . ( $snaps ? "; $snaps undo snapshot(s) on server" : '' ), $found );
	}

	private function smoke( $assoc ) {
		$home  = self::u( home_url( '/' ) );
		$host  = wp_parse_url( $home, PHP_URL_HOST );
		$post  = get_posts( array( 'numberposts' => 1, 'post_status' => 'publish', 'post_type' => 'post' ) );
		$tests = array(
			'home'     => array( $home, 200 ),
			'post'     => array( $post ? self::u( get_permalink( $post[0] ) ) : $home, 200 ),
			'404'      => array( self::u( home_url( '/grok-health-' . wp_rand( 100000, 999999 ) . '/' ) ), 404 ),
			'wp-login' => array( self::u( wp_login_url() ), 200 ),
		);
		$edge = isset( $assoc['edge'] );
		$det  = array();
		$bad  = 0;
		$mh   = array();
		foreach ( $tests as $name => $t ) {
			$ch = curl_init( $t[0] );
			curl_setopt_array( $ch, array(
				CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true,
				CURLOPT_USERAGENT => 'grok-health/0.1 (+wp-cli)', CURLOPT_SSL_VERIFYPEER => $edge,
			) );
			if ( ! $edge ) {
				curl_setopt( $ch, CURLOPT_RESOLVE, array( "$host:443:127.0.0.1" ) );
			} else {
				// The Cloudflare skip rule matches the server's IPv4 address; over IPv6 it would be geo-challenged.
				curl_setopt( $ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
			}
			$body = curl_exec( $ch );
			$code = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			$ms   = (int) round( curl_getinfo( $ch, CURLINFO_TOTAL_TIME ) * 1000 );
			$cache = preg_match( '/^fastcgi-cache:\s*(\S+)/mi', (string) $body, $m ) ? " cache=$m[1]" : '';
			$fatal = preg_match( '/(Fatal error|There has been a critical error)/i', (string) $body ) ? ' CRITICAL-ERROR-TEXT' : '';
			if ( $code !== $t[1] || $fatal ) {
				$bad++;
			}
			$det[ $name ] = sprintf( '%d in %d ms%s%s  %s', $code, $ms, $cache, $fatal, wp_parse_url( $t[0], PHP_URL_PATH ) );
		}
		$sum = implode( ', ', array_map( function ( $k, $v ) { return $k . ' ' . strtok( $v, ' ' ) . ' ' . preg_replace( '/^\d+ in (\d+ ms).*/', '$1', $v ); }, array_keys( $det ), $det ) );
		$this->add( 'smoke test (' . ( $edge ? 'edge' : 'origin' ) . ')', $bad ? 'FAIL' : 'OK', $sum, $det );
	}
}
