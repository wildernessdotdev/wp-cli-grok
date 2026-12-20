<?php
class Grok_Util {
	public static function stderr( $msg ) {
		fwrite( STDERR, $msg . "\n" );
	}
	public static function home() {
		$h = getenv( 'HOME' );
		return $h ? rtrim( $h, '/' ) : sys_get_temp_dir();
	}
	public static function human_bytes( $b ) {
		$u = array( 'B', 'KB', 'MB', 'GB' );
		$i = 0;
		while ( $b >= 1024 && $i < 3 ) {
			$b /= 1024;
			$i++;
		}
		return round( $b, $i ? 1 : 0 ) . ' ' . $u[ $i ];
	}
	/** Command path from positional args, e.g. ['option','update','x'] => 'option update'. */
	public static function cmd_path( $args, $depth = 2 ) {
		return implode( ' ', array_slice( $args, 0, $depth ) );
	}
}
