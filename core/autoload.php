<?php
/**
 * PSR-4 autoloader for CodConfirm\Core (used when Composer is not available, e.g. inside the WordPress plugin).
 *
 * @package CodConfirm\Core
 */

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'CodConfirm\\Core\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
