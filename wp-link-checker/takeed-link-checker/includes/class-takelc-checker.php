<?php
/**
 * Checks one address over HTTP.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * HEAD first; GET (first 1 KB only) when HEAD is refused or fails. Redirects are followed (at most 5) and the final
 * address is recorded. Requests use WordPress' safe HTTP API, so addresses inside a private network are refused.
 */
final class TAKELC_Checker {

	const MAX_REDIRECTS = 5;

	/**
	 * Request arguments.
	 *
	 * @param string $method HEAD or GET.
	 * @return array
	 */
	private static function args( $method ) {
		$args = array(
			'timeout'             => (int) apply_filters( 'takelc_timeout', TAKELC_Guard::TIMEOUT ),
			'redirection'         => self::MAX_REDIRECTS,
			'user-agent'          => self::user_agent(),
			'headers'             => array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.9',
			),
			'sslverify'           => true,
			'limit_response_size' => 1024,
		);
		if ( 'GET' === $method ) {
			$args['headers']['Range'] = 'bytes=0-1023';
		}
		return $args;
	}

	/**
	 * A browser-like User-Agent that says who is asking.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 TakeedLinkChecker/' . TAKELC_VERSION . ' (+' . home_url( '/' ) . ')';
	}

	/**
	 * Reads a response into the plain array TAKELC_Classifier expects.
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $url      Checked address.
	 * @return array
	 */
	private static function read( $response, $url ) {
		if ( is_wp_error( $response ) ) {
			return array(
				'code'      => 0,
				'error'     => $response->get_error_message(),
				'headers'   => array(),
				'body'      => '',
				'url'       => $url,
				'redirects' => 0,
				'final_url' => $url,
			);
		}
		$headers = array();
		$raw     = wp_remote_retrieve_headers( $response );
		$all     = is_object( $raw ) && method_exists( $raw, 'getAll' ) ? $raw->getAll() : (array) $raw;
		foreach ( $all as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? implode( ',', $v ) : (string) $v;
		}
		$redirects = 0;
		$final     = $url;
		$object    = isset( $response['http_response'] ) && is_object( $response['http_response'] ) && method_exists( $response['http_response'], 'get_response_object' ) ? $response['http_response']->get_response_object() : null;
		if ( $object ) {
			$redirects = isset( $object->history ) && is_array( $object->history ) ? count( $object->history ) : 0;
			$final     = isset( $object->url ) && '' !== $object->url ? (string) $object->url : $url;
		}
		return array(
			'code'      => (int) wp_remote_retrieve_response_code( $response ),
			'error'     => '',
			'headers'   => $headers,
			'body'      => (string) wp_remote_retrieve_body( $response ),
			'url'       => $final,
			'redirects' => $redirects,
			'final_url' => $final,
		);
	}

	/**
	 * Checks an address.
	 *
	 * @param string $url      Normalised address.
	 * @param bool   $internal Whether the address is on this site.
	 * @return array Keys: class, reason, code, final_url, redirects.
	 */
	public static function check( $url, $internal = false ) {
		$r = self::read( wp_safe_remote_head( $url, self::args( 'HEAD' ) ), $url );
		// HEAD refused or failed: ask again with GET and read the first kilobyte (it may be a bot-protection page).
		if ( 0 === $r['code'] || in_array( $r['code'], array( 403, 405, 501 ), true ) ) {
			$g = self::read( wp_safe_remote_get( $url, self::args( 'GET' ) ), $url );
			if ( $g['code'] > 0 || 0 === $r['code'] ) {
				$r = $g;
			}
		}
		$r['url']               = $url; // Classification looks at the address that was asked (Amazon rule), not at where it ended.
		list( $class, $reason ) = TAKELC_Classifier::classify( $r );

		// A transport error on a link to this very site is not proof: some hosts cannot call themselves. Ask WordPress.
		if ( TAKELC_Classifier::FAIL === $class && 0 === $r['code'] && $internal && self::resolves_internally( $url ) ) {
			$class  = TAKELC_Classifier::OK;
			$reason = 'internal-resolve';
		}
		return array(
			'class'     => $class,
			'reason'    => $reason,
			'code'      => (int) $r['code'],
			'final_url' => $r['final_url'],
			'redirects' => (int) $r['redirects'],
		);
	}

	/**
	 * Whether WordPress itself knows the address (a post, a page, a term, the home page).
	 *
	 * @param string $url Address on this site.
	 * @return bool
	 */
	private static function resolves_internally( $url ) {
		if ( untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			return true;
		}
		return url_to_postid( $url ) > 0;
	}
}
