<?php
/**
 * Unit tests of the pure classes: no WordPress needed.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
function wp_parse_url( $url, $component = -1 ) { // phpcs:ignore
	return parse_url( $url, $component );
}
$dir = dirname( __DIR__, 2 ) . '/takeed-link-checker/includes/';
foreach ( array( 'url', 'classifier', 'verdict', 'guard' ) as $f ) {
	require $dir . "class-takelc-$f.php";
}
