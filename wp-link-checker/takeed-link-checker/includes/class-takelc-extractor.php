<?php
/**
 * Finds the links and images in content.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads classic and block content. HTML is read with the DOM parser (no regular expressions on HTML);
 * block attributes (for example the address of a Cover or Navigation Link block) are read from parse_blocks().
 */
final class TAKELC_Extractor {

	/**
	 * Block attribute names that hold an address.
	 */
	const URL_ATTRS = array( 'url', 'href', 'link', 'linkUrl', 'mediaLink', 'mediaUrl' );

	/**
	 * Blocks whose "url" attribute is an image.
	 */
	const IMAGE_BLOCKS = array( 'core/cover', 'core/image', 'core/media-text' );

	/**
	 * Links and images of a piece of content.
	 *
	 * @param string $content    Post content (HTML, with or without block comments).
	 * @param string $home_url   Site URL (to resolve relative addresses).
	 * @return array[] Each: array( url (normalised), kind (a|img), anchor ), one entry per URL and kind.
	 */
	public static function extract( $content, $home_url ) {
		$content = (string) $content;
		$found   = array();
		if ( '' === trim( $content ) ) {
			return $found;
		}
		foreach ( self::from_html( $content ) as $item ) {
			$url = TAKELC_Url::normalize( $item[0], $home_url );
			if ( null !== $url ) {
				$found[ $url . '|' . $item[1] ] = isset( $found[ $url . '|' . $item[1] ] ) ? $found[ $url . '|' . $item[1] ] : array( $url, $item[1], $item[2] );
			}
		}
		if ( false !== strpos( $content, '<!-- wp:' ) && function_exists( 'parse_blocks' ) ) {
			foreach ( self::from_blocks( parse_blocks( $content ) ) as $item ) {
				$url = TAKELC_Url::normalize( $item[0], $home_url );
				if ( null !== $url && ! isset( $found[ $url . '|' . $item[1] ] ) ) {
					$found[ $url . '|' . $item[1] ] = array( $url, $item[1], $item[2] );
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * Raw hrefs and srcs of an HTML string: array( raw, kind, anchor ).
	 *
	 * @param string $html HTML.
	 * @return array[]
	 */
	public static function from_html( $html ) {
		$out = array();
		if ( ! class_exists( 'DOMDocument' ) || ( false === stripos( $html, '<a' ) && false === stripos( $html, '<img' ) ) ) {
			return $out;
		}
		$previous = libxml_use_internal_errors( true );
		$dom      = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new DOMXPath( $dom );
		foreach ( $xpath->query( '//a[@href] | //area[@href]' ) as $node ) {
			$anchor = trim( preg_replace( '/\s+/u', ' ', $node->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			if ( '' === $anchor && $node->getElementsByTagName( 'img' )->length ) {
				$img    = $node->getElementsByTagName( 'img' )->item( 0 );
				$anchor = $img->getAttribute( 'alt' ) ? $img->getAttribute( 'alt' ) : '[image]';
			}
			$out[] = array( $node->getAttribute( 'href' ), 'a', $anchor );
		}
		foreach ( $xpath->query( '//img[@src]' ) as $node ) {
			$out[] = array( $node->getAttribute( 'src' ), 'img', $node->getAttribute( 'alt' ) );
		}
		return $out;
	}

	/**
	 * Addresses held in block attributes: array( raw, kind, anchor ).
	 *
	 * @param array $blocks Result of parse_blocks().
	 * @return array[]
	 */
	public static function from_blocks( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			foreach ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array() as $key => $value ) {
				if ( in_array( $key, self::URL_ATTRS, true ) && is_string( $value ) && preg_match( '#^(https?:)?//|^/#i', $value ) ) {
					$is_image = in_array( $name, self::IMAGE_BLOCKS, true ) && in_array( $key, array( 'url', 'mediaUrl' ), true );
					$label    = isset( $block['attrs']['label'] ) ? wp_strip_all_tags( (string) $block['attrs']['label'] ) : '';
					$out[]    = array( $value, $is_image ? 'img' : 'a', $label );
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::from_blocks( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}
}
