<?php
/**
 * Dev tool: regenerates takeed-cod-order-confirmation/languages/takeed-cod-order-confirmation.pot from the source.
 * usage: php wp-plugin/make-pot.php
 *
 * Reads __(), _e(), esc_html__(), esc_html_e(), esc_attr__(), esc_attr_e(), _x() and _n() calls with a string
 * literal, keeps the "translators:" comment above a call and marks printf-style strings with php-format.
 */
$slug    = 'takeed-cod-order-confirmation';
$dir     = __DIR__ . '/' . $slug;
$version = '';
if ( preg_match( '/^ \* Version:\s*(\S+)/m', (string) file_get_contents( $dir . '/' . $slug . '.php' ), $m ) ) {
	$version = $m[1];
}
$funcs   = array(
	'__'         => array( 'msgid' ),
	'esc_html__' => array( 'msgid' ),
	'esc_attr__' => array( 'msgid' ),
	'esc_html_e' => array( 'msgid' ),
	'esc_attr_e' => array( 'msgid' ),
	'_e'         => array( 'msgid' ),
	'_x'         => array( 'msgid', 'ctx' ),
	'_n'         => array( 'msgid', 'plural' ),
);
$entries = array();
$files   = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	if ( 'php' === $f->getExtension() && false === strpos( $f->getPathname(), '/includes/core/' ) ) {
		$files[] = $f->getPathname();
	}
}
sort( $files );
foreach ( $files as $file ) {
	$tokens = token_get_all( file_get_contents( $file ) );
	$n      = count( $tokens );
	for ( $i = 0; $i < $n; $i++ ) {
		if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || ! isset( $funcs[ $tokens[ $i ][1] ] ) ) {
			continue;
		}
		$name  = $tokens[ $i ][1];
		$line  = $tokens[ $i ][2];
		$args  = array();
		$depth = 0;
		for ( $j = $i + 1; $j < $n; $j++ ) {
			$t = $tokens[ $j ];
			if ( '(' === $t ) {
				++$depth;
			} elseif ( ')' === $t ) {
				--$depth;
				if ( 0 === $depth ) {
					break;
				}
			} elseif ( 1 === $depth && is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
				$quote  = $t[1][0];
				$body   = substr( $t[1], 1, -1 );
				$args[] = "'" === $quote ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $body ) : stripcslashes( $body );
			}
		}
		if ( ! $args ) {
			continue;
		}
		// "translators:" comment: the closest comment token before the call (also inside the call's own line).
		$note = '';
		for ( $k = $i - 1; $k >= 0 && $k > $i - 12; $k-- ) {
			if ( is_array( $tokens[ $k ] ) && in_array( $tokens[ $k ][0], array( T_COMMENT, T_DOC_COMMENT ), true ) && false !== stripos( $tokens[ $k ][1], 'translators:' ) && $line - $tokens[ $k ][2] <= 2 ) {
				$note = trim( preg_replace( '#^/\*+|\*+/$#', '', trim( $tokens[ $k ][1] ) ) );
				$note = trim( preg_replace( '/\s*\n\s*\*?\s*/', ' ', $note ) );
				break;
			}
		}
		$kind   = $funcs[ $name ];
		$msgid  = $args[0];
		$ctx    = in_array( 'ctx', $kind, true ) ? ( $args[1] ?? '' ) : '';
		$plural = in_array( 'plural', $kind, true ) ? ( $args[1] ?? '' ) : '';
		$key    = $ctx . "\x04" . $msgid;
		if ( ! isset( $entries[ $key ] ) ) {
			$entries[ $key ] = array( 'id' => $msgid, 'ctx' => $ctx, 'plural' => $plural, 'refs' => array(), 'note' => $note );
		}
		$entries[ $key ]['refs'][] = substr( $file, strlen( $dir ) + 1 ) . ':' . $line;
		if ( '' === $entries[ $key ]['note'] ) {
			$entries[ $key ]['note'] = $note;
		}
	}
}
$q   = function ( $s ) {
	return '"' . str_replace( array( '\\', '"', "\n" ), array( '\\\\', '\\"', '\\n' ), $s ) . '"';
};
$out = "# Copyright (C) 2026 Anis Hamdi\n# This file is distributed under the GPL-2.0-or-later.\n"
	. "msgid \"\"\nmsgstr \"\"\n"
	. "\"Project-Id-Version: Takeed COD Buyer Confirmation for WooCommerce $version\\n\"\n"
	. "\"Report-Msgid-Bugs-To: https://wordpress.org/support/plugin/$slug\\n\"\n"
	. "\"Last-Translator: FULL NAME <EMAIL@ADDRESS>\\n\"\n\"Language-Team: LANGUAGE <LL@li.org>\\n\"\n"
	. "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n"
	. "\"Plural-Forms: nplurals=2; plural=(n != 1);\\n\"\n\"X-Domain: $slug\\n\"\n\n";
foreach ( $entries as $e ) {
	if ( '' !== $e['note'] ) {
		$out .= '#. ' . $e['note'] . "\n";
	}
	$out .= '#: ' . implode( ' ', array_unique( $e['refs'] ) ) . "\n";
	if ( preg_match( '/%(?:\d+\$)?[sd]/', $e['id'] ) ) {
		$out .= "#, php-format\n";
	}
	if ( '' !== $e['ctx'] ) {
		$out .= 'msgctxt ' . $q( $e['ctx'] ) . "\n";
	}
	$out .= 'msgid ' . $q( $e['id'] ) . "\n";
	if ( '' !== $e['plural'] ) {
		$out .= 'msgid_plural ' . $q( $e['plural'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\n";
	} else {
		$out .= "msgstr \"\"\n\n";
	}
}
file_put_contents( $dir . '/languages/' . $slug . '.pot', $out );
echo count( $entries ) . " strings -> languages/$slug.pot\n";
