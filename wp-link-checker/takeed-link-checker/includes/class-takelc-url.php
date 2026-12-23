<?php
/**
 * URL helpers: normalising, classifying and exclude patterns.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers (no WordPress calls), so they can be tested on their own.
 */
final class TAKELC_Url {

	const MAX_LENGTH = 2000;

	/**
	 * Turns an href or src found in content into the canonical http(s) URL that is stored and checked.
	 * Returns null for anything that is not a checkable web address (mailto:, tel:, javascript:, data:, "#anchor", empty).
	 *
	 * @param string $raw      Value of the attribute.
	 * @param string $home_url Site home URL (to resolve relative addresses).
	 * @return string|null
	 */
	public static function normalize( $raw, $home_url ) {
		$raw = trim( html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$raw = preg_replace( '/[\x00-\x1F\x7F]/', '', $raw );
		if ( '' === $raw || '#' === $raw[0] || strlen( $raw ) > self::MAX_LENGTH ) {
			return null;
		}
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $raw, $m ) && ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) {
			return null; // Not a web address: mail, phone, script, data, app links.
		}
		$home = wp_parse_url( $home_url );
		if ( ! $home || empty( $home['host'] ) ) {
			return null;
		}
		$scheme = isset( $home['scheme'] ) ? $home['scheme'] : 'https';
		if ( 0 === strpos( $raw, '//' ) ) {
			$raw = $scheme . ':' . $raw;
		} elseif ( ! preg_match( '#^https?://#i', $raw ) ) {
			$base = $scheme . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
			$raw  = ( '/' === $raw[0] ? $base . $raw : rtrim( $base . ( isset( $home['path'] ) ? $home['path'] : '' ), '/' ) . '/' . $raw );
		}
		$raw = preg_replace( '/#.*$/', '', $raw );
		$p   = wp_parse_url( $raw );
		if ( ! $p || empty( $p['host'] ) || ! isset( $p['scheme'] ) ) {
			return null;
		}
		$scheme = strtolower( $p['scheme'] );
		$host   = strtolower( $p['host'] );
		$port   = isset( $p['port'] ) && ! ( ( 'http' === $scheme && 80 === $p['port'] ) || ( 'https' === $scheme && 443 === $p['port'] ) ) ? ':' . $p['port'] : '';
		$path   = isset( $p['path'] ) && '' !== $p['path'] ? $p['path'] : '/';
		$query  = isset( $p['query'] ) && '' !== $p['query'] ? '?' . $p['query'] : '';
		// Credentials ("user:pass@host") are never kept: not in the database, not on screen, not in the e-mail.
		return $scheme . '://' . $host . $port . str_replace( ' ', '%20', $path ) . str_replace( ' ', '%20', $query );
	}

	/**
	 * Removes "user:pass@" from any address (for example the final address of a redirect).
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function strip_userinfo( $url ) {
		return (string) preg_replace( '#^([a-z][a-z0-9+.\-]*://)[^/?\#@]*@#i', '$1', (string) $url );
	}

	/**
	 * Host of a normalised URL, lowercase, without "www.".
	 *
	 * @param string $url Normalised URL.
	 * @return string
	 */
	public static function host( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return preg_replace( '/^www\./', '', strtolower( $host ) );
	}

	/**
	 * Whether a normalised URL points to this site.
	 *
	 * @param string $url      Normalised URL.
	 * @param string $home_url Site home URL.
	 * @return bool
	 */
	public static function is_internal( $url, $home_url ) {
		return '' !== self::host( $url ) && self::host( $url ) === self::host( $home_url );
	}

	/**
	 * Hash used as the unique key of a URL.
	 *
	 * @param string $url Normalised URL.
	 * @return string
	 */
	public static function hash( $url ) {
		return md5( $url );
	}

	/**
	 * Whether a URL matches one of the exclude patterns (one per line). A pattern with "*" matches the whole URL
	 * ("*" = anything); a pattern without "*" matches when the URL contains it.
	 *
	 * @param string          $url      Normalised URL.
	 * @param string|string[] $patterns Newline separated text or a list.
	 * @return bool
	 */
	public static function is_excluded( $url, $patterns ) {
		$list = is_array( $patterns ) ? $patterns : preg_split( '/\r\n|\r|\n/', (string) $patterns );
		foreach ( $list as $pattern ) {
			$pattern = trim( (string) $pattern );
			if ( '' === $pattern || 0 === strpos( $pattern, '#' ) ) {
				continue;
			}
			if ( false === strpos( $pattern, '*' ) ) {
				if ( false !== stripos( $url, $pattern ) ) {
					return true;
				}
				continue;
			}
			$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/i';
			if ( 1 === preg_match( $regex, $url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a host belongs to Amazon (product pages answer robots with 503 or a captcha page).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_amazon( $url ) {
		return 1 === preg_match( '/(^|\.)(amazon\.[a-z.]{2,6}|amzn\.[a-z]{2,4}|a\.co)$/', self::host( $url ) );
	}
}
