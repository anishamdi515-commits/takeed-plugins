<?php
/**
 * Safe edits of links inside content.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Changes the address of a link everywhere in a piece of content, or removes the link and keeps its text.
 *
 * - Content is split with parse_blocks() and written back with serialize_blocks(); only blocks that really contain
 *   the link are touched, and nothing is written when nothing matched.
 * - Addresses are changed with WP_HTML_Tag_Processor (it keeps the markup as it is).
 * - A link is removed by cutting exactly its opening and closing tag (found with the tag processor and a plain
 *   search for the matching closing tag), never with a regular expression.
 * - Every edit is verified: the links that remain and the visible text must be exactly what was expected,
 *   otherwise the edit is refused and nothing is written.
 */
final class TAKELC_Editor {

	/**
	 * Changes the address of every link and image that points to $old.
	 *
	 * @param string $content  Post content.
	 * @param string $old      Normalised address to replace.
	 * @param string $new_url  New address.
	 * @param string $home_url Site URL.
	 * @return array|WP_Error array( content, count ).
	 */
	public static function replace_url( $content, $old, $new_url, $home_url ) {
		$count  = 0;
		$blocks = parse_blocks( (string) $content );
		$blocks = self::walk(
			$blocks,
			function ( array $block ) use ( $old, $new_url, $home_url, &$count ) {
				foreach ( $block['innerContent'] as $i => $piece ) {
					if ( is_string( $piece ) && '' !== $piece ) {
						list( $html, $n ) = self::replace_in_html( $piece, $old, $new_url, $home_url );
						if ( $n ) {
							$block['innerContent'][ $i ] = $html;
							$count                      += $n;
						}
					}
				}
				if ( ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
					foreach ( TAKELC_Extractor::URL_ATTRS as $key ) {
						if ( isset( $block['attrs'][ $key ] ) && is_string( $block['attrs'][ $key ] ) && TAKELC_Url::normalize( $block['attrs'][ $key ], $home_url ) === $old ) {
							$block['attrs'][ $key ] = $new_url;
							++$count;
						}
					}
				}
				return $block;
			}
		);
		if ( 0 === $count ) {
			return array(
				'content' => (string) $content,
				'count'   => 0,
			);
		}
		$result = serialize_blocks( $blocks );
		// Verify: the address is gone, the new one is there, nothing else moved.
		$before    = self::addresses( $content, $home_url );
		$after     = self::addresses( $result, $home_url );
		$expect    = $before;
		$new_url_n = TAKELC_Url::normalize( $new_url, $home_url );
		foreach ( $expect as $k => $u ) {
			if ( $u === $old ) {
				$expect[ $k ] = $new_url_n;
			}
		}
		if ( self::visible_text( $content ) !== self::visible_text( $result ) || self::sorted( $expect ) !== self::sorted( $after ) ) {
			return new WP_Error( 'takelc_verify', __( 'The content could not be changed safely, so nothing was changed. Edit the link in the editor.', 'takeed-link-checker' ) );
		}
		return array(
			'content' => $result,
			'count'   => $count,
		);
	}

	/**
	 * Removes every link to $old and keeps the link text (images are kept too).
	 *
	 * @param string $content  Post content.
	 * @param string $old      Normalised address.
	 * @param string $home_url Site URL.
	 * @return array|WP_Error array( content, count ).
	 */
	public static function unlink_url( $content, $old, $home_url ) {
		$count  = 0;
		$blocks = parse_blocks( (string) $content );
		$blocks = self::walk(
			$blocks,
			function ( array $block ) use ( $old, $home_url, &$count ) {
				foreach ( $block['innerContent'] as $i => $piece ) {
					if ( is_string( $piece ) && '' !== $piece ) {
						list( $html, $n ) = self::unlink_in_html( $piece, $old, $home_url );
						if ( $n ) {
							$block['innerContent'][ $i ] = $html;
							$count                      += $n;
						}
					}
				}
				return $block;
			}
		);
		if ( 0 === $count ) {
			return array(
				'content' => (string) $content,
				'count'   => 0,
			);
		}
		$result = serialize_blocks( $blocks );
		$before = array_filter(
			self::addresses( $content, $home_url, 'a' ),
			function ( $u ) use ( $old ) {
				return $u !== $old;
			}
		);
		$after  = self::addresses( $result, $home_url, 'a' );
		if ( self::visible_text( $content ) !== self::visible_text( $result ) || self::sorted( $before ) !== self::sorted( $after ) || self::addresses( $content, $home_url, 'img' ) !== self::addresses( $result, $home_url, 'img' ) ) {
			return new WP_Error( 'takelc_verify', __( 'The link could not be removed safely, so nothing was changed. Remove it in the editor.', 'takeed-link-checker' ) );
		}
		return array(
			'content' => $result,
			'count'   => $count,
		);
	}

	/**
	 * Applies a callback to every block, inner blocks included.
	 *
	 * @param array    $blocks Blocks.
	 * @param callable $callback     Callback.
	 * @return array
	 */
	private static function walk( array $blocks, callable $callback ) {
		foreach ( $blocks as $i => $block ) {
			$block = $callback( $block );
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::walk( $block['innerBlocks'], $callback );
			}
			$blocks[ $i ] = $block;
		}
		return $blocks;
	}

	/**
	 * Changes href / src values in an HTML string.
	 *
	 * @param string $html     HTML.
	 * @param string $old      Normalised address.
	 * @param string $new_url  New address.
	 * @param string $home_url Site URL.
	 * @return array array( html, count ).
	 */
	public static function replace_in_html( $html, $old, $new_url, $home_url ) {
		$count = 0;
		$p     = new WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag() ) {
			$tag  = $p->get_tag();
			$attr = ( 'A' === $tag || 'AREA' === $tag ) ? 'href' : ( 'IMG' === $tag ? 'src' : '' );
			if ( '' === $attr ) {
				continue;
			}
			$value = $p->get_attribute( $attr );
			if ( is_string( $value ) && TAKELC_Url::normalize( $value, $home_url ) === $old ) {
				$p->set_attribute( $attr, $new_url );
				++$count;
			}
		}
		return array( $count ? $p->get_updated_html() : $html, $count );
	}

	/**
	 * Removes the <a> wrappers that point to $old and keeps what was inside them.
	 *
	 * @param string $html     HTML.
	 * @param string $old      Normalised address.
	 * @param string $home_url Site URL.
	 * @return array array( html, count ).
	 */
	public static function unlink_in_html( $html, $old, $home_url ) {
		$count  = 0;
		$offset = 0;
		$start  = self::next_anchor( $html, $offset );
		while ( null !== $start ) {
			$end = self::tag_end( $html, $start );
			if ( null === $end ) {
				break;
			}
			$close = stripos( $html, '</a', $end );
			if ( false === $close ) {
				break;
			}
			$close_end = strpos( $html, '>', $close );
			if ( false === $close_end ) {
				break;
			}
			$tag  = new WP_HTML_Tag_Processor( substr( $html, $start, $end - $start + 1 ) );
			$href = $tag->next_tag( 'a' ) ? $tag->get_attribute( 'href' ) : null;
			if ( is_string( $href ) && TAKELC_Url::normalize( $href, $home_url ) === $old ) {
				$inner  = substr( $html, $end + 1, $close - $end - 1 );
				$html   = substr( $html, 0, $start ) . $inner . substr( $html, $close_end + 1 );
				$offset = $start + strlen( $inner );
				++$count;
			} else {
				$offset = $close_end + 1;
			}
			$start = self::next_anchor( $html, $offset );
		}
		return array( $html, $count );
	}

	/**
	 * Position of the next "<a" that really starts an anchor tag (followed by a space or ">").
	 *
	 * @param string $html   HTML.
	 * @param int    $offset Where to start looking.
	 * @return int|null
	 */
	private static function next_anchor( $html, $offset ) {
		$pos = stripos( $html, '<a', $offset );
		while ( false !== $pos ) {
			$next = isset( $html[ $pos + 2 ] ) ? $html[ $pos + 2 ] : '';
			if ( '>' === $next || ' ' === $next || "\t" === $next || "\n" === $next || "\r" === $next || "\f" === $next ) {
				return $pos;
			}
			$pos = stripos( $html, '<a', $pos + 2 );
		}
		return null;
	}

	/**
	 * Position of the ">" that ends the tag starting at $start (quotes in attributes are respected).
	 *
	 * @param string $html  HTML.
	 * @param int    $start Position of "<".
	 * @return int|null
	 */
	private static function tag_end( $html, $start ) {
		$quote = '';
		$len   = strlen( $html );
		for ( $i = $start + 1; $i < $len; $i++ ) {
			$c = $html[ $i ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
			} elseif ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '>' === $c ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Normalised addresses found in content, in document order.
	 *
	 * @param string      $content  Content.
	 * @param string      $home_url Site URL.
	 * @param string|null $kind     a | img | null for both.
	 * @return string[]
	 */
	private static function addresses( $content, $home_url, $kind = null ) {
		$out = array();
		foreach ( TAKELC_Extractor::from_html( $content ) as $item ) {
			if ( null === $kind || $kind === $item[1] ) {
				$url = TAKELC_Url::normalize( $item[0], $home_url );
				if ( null !== $url ) {
					$out[] = $url;
				}
			}
		}
		foreach ( function_exists( 'parse_blocks' ) ? TAKELC_Extractor::from_blocks( parse_blocks( $content ) ) : array() as $item ) {
			if ( null === $kind || $kind === $item[1] ) {
				$url = TAKELC_Url::normalize( $item[0], $home_url );
				if ( null !== $url ) {
					$out[] = $url;
				}
			}
		}
		return $out;
	}

	/**
	 * Sorted copy (the order of addresses may change when a block is re-serialised, their set may not).
	 *
	 * @param string[] $items Addresses.
	 * @return string[]
	 */
	private static function sorted( array $items ) {
		sort( $items );
		return $items;
	}

	/**
	 * Visible text of content, whitespace collapsed.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function visible_text( $content ) {
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	}
}
