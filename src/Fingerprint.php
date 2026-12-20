<?php
/** wp grok fingerprint: read-only JSON snapshot used for diffing two copies of a site. */
class Grok_Fingerprint {
	const OPTIONS = array( 'blogname', 'blogdescription', 'permalink_structure', 'timezone_string', 'date_format', 'time_format', 'posts_per_page',
		'show_on_front', 'page_on_front', 'page_for_posts', 'default_comment_status', 'blog_public', 'WPLANG', 'start_of_week', 'users_can_register', 'default_role', 'template', 'stylesheet' );
	const TYPES   = array( 'post', 'page', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wpcf7_contact_form' );

	public static function command( $args, $assoc ) {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$home = untrailingslashit( get_option( 'home' ) );
		$norm = function ( $s ) use ( $home ) {
			return str_replace( array( $home, str_replace( '/', '\/', $home ) ), array( '{{HOME}}', '{{HOME_ESC}}' ), (string) $s );
		};
		$fp = array( 'home' => $home, 'wp' => get_bloginfo( 'version' ), 'generated' => gmdate( 'c' ) );
		foreach ( get_plugins() as $file => $p ) {
			$fp['plugins'][ $file ] = array( 'version' => $p['Version'], 'active' => is_plugin_active( $file ) );
		}
		foreach ( wp_get_themes() as $slug => $t ) {
			$fp['themes'][ $slug ] = $t->get( 'Version' );
		}
		$fp['active_theme'] = get_stylesheet();
		foreach ( self::OPTIONS as $o ) {
			$v = get_option( $o );
			$fp['options'][ $o ] = is_scalar( $v ) || null === $v ? $norm( $v ) : $norm( wp_json_encode( $v ) );
		}
		$fp['counts'] = array();
		foreach ( $wpdb->get_results( "SELECT post_type, post_status, COUNT(*) n FROM {$wpdb->posts} GROUP BY post_type, post_status", ARRAY_A ) as $r ) {
			$fp['counts'][ $r['post_type'] . ':' . $r['post_status'] ] = (int) $r['n'];
		}
		$in   = "'" . implode( "','", self::TYPES ) . "'";
		$rows = $wpdb->get_results( "SELECT ID, post_type, post_status, post_name, post_title, post_content, post_excerpt, post_modified_gmt, post_parent, menu_order FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status NOT IN ('auto-draft','inherit')", ARRAY_A );
		foreach ( $rows as $r ) {
			$fp['posts'][ $r['ID'] ] = array(
				'type' => $r['post_type'], 'status' => $r['post_status'], 'name' => $r['post_name'], 'title' => $r['post_title'],
				'modified_gmt' => $r['post_modified_gmt'],
				'hash' => md5( $norm( $r['post_title'] . "\0" . $r['post_content'] . "\0" . $r['post_excerpt'] . "\0" . $r['post_status'] . "\0" . $r['post_name'] . "\0" . $r['post_parent'] . "\0" . $r['menu_order'] ) ),
			);
		}
		if ( ! isset( $assoc['skip-files'] ) ) {
			foreach ( array( 'themes' => get_theme_root(), 'plugins' => WP_PLUGIN_DIR ) as $kind => $root ) {
				foreach ( glob( $root . '/*', GLOB_ONLYDIR ) as $dir ) {
					$files = array();
					$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
					foreach ( $it as $f ) {
						if ( $f->isFile() ) {
							$files[ substr( $f->getPathname(), strlen( $dir ) + 1 ) ] = md5_file( $f->getPathname() );
						}
					}
					ksort( $files );
					$fp['files'][ $kind ][ basename( $dir ) ] = array( 'sum' => md5( json_encode( $files ) ), 'count' => count( $files ), 'files' => $files );
				}
			}
		}
		WP_CLI::line( json_encode( $fp, JSON_UNESCAPED_SLASHES ) );
	}
}
