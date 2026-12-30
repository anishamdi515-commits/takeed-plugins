<?php
/**
 * Links of pages built with Elementor.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Elementor keeps the real page in the "_elementor_data" field (JSON) and only a plain copy in the post content.
 * Visitors see the field, so links are read from it and changed in it; changing the copy alone would leave the page
 * as it was. Used only while Elementor is active: without it, WordPress shows the post content.
 *
 * - Read: what a visitor can see. Controls that are switched off, addresses filled by a dynamic tag and widgets whose
 *   add-on is not active are left out, so they are never reported.
 * - Write: only the address changes. The result is read back and compared before it is saved, then Elementor rebuilds
 *   its plain copy and its cached CSS and HTML of that page.
 */
final class TAKELC_Elementor {

	const DATA = '_elementor_data';
	const MODE = '_elementor_edit_mode';

	/**
	 * Settings that may name a link, in order of preference.
	 */
	const LABELS = array( 'text', 'title', 'title_text', 'heading', 'item_title', 'tab_title', 'testimonial_name', 'label', 'name', 'alt', 'caption' );

	/**
	 * Whether Elementor is running.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( '\Elementor\Plugin' ) && ! empty( \Elementor\Plugin::$instance->elements_manager ) && ! empty( \Elementor\Plugin::$instance->db );
	}

	/**
	 * Whether visitors see the Elementor version of a post.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_built( $post_id ) {
		return self::active() && 'builder' === get_post_meta( $post_id, self::MODE, true ) && null !== self::data( $post_id );
	}

	/**
	 * Elements of a post.
	 *
	 * @param int $post_id Post id.
	 * @return array|null Null when there is nothing readable.
	 */
	private static function data( $post_id ) {
		$raw  = get_post_meta( $post_id, self::DATA, true );
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : $raw;
		return is_array( $data ) && $data ? $data : null;
	}

	/**
	 * Links and images of a post, in the format of TAKELC_Extractor::extract().
	 *
	 * @param int    $post_id  Post id.
	 * @param string $home_url Site URL.
	 * @return array[]
	 */
	public static function extract( $post_id, $home_url ) {
		$found = array();
		$data  = self::data( $post_id );
		foreach ( self::read( null === $data ? array() : $data ) as $item ) {
			$url = TAKELC_Url::normalize( $item[0], $home_url );
			if ( null !== $url && ! isset( $found[ $url . '|' . $item[1] ] ) ) {
				$found[ $url . '|' . $item[1] ] = array( $url, $item[1], $item[2] );
			}
		}
		return array_values( $found );
	}

	/**
	 * Changes or removes a link in a post and saves it.
	 *
	 * @param int    $post_id  Post id (the caller has checked that the user may edit it).
	 * @param string $op       edit | unlink.
	 * @param string $old      Normalised address.
	 * @param string $to       New address (edit).
	 * @param string $home_url Site URL.
	 * @return int|WP_Error Number of links changed (0: the visible page does not use the address).
	 */
	public static function change( $post_id, $op, $old, $to, $home_url ) {
		$data = self::data( $post_id );
		if ( null === $data ) {
			return 0;
		}
		$job = array(
			'op'    => $op,
			'old'   => $old,
			'to'    => $to,
			'home'  => $home_url,
			'count' => 0,
			'found' => array(),
		);
		$new = self::walk_elements( $data, $job );
		if ( 0 === $job['count'] ) {
			return 0;
		}
		if ( self::has_open_changes( $post_id ) ) {
			return new WP_Error( 'takelc_draft', 'Unpublished changes.' );
		}
		// Verify: only the wanted address changed, every other link is still there.
		$expect = array();
		foreach ( self::addresses( $data, $home_url ) as $item ) {
			if ( $item[0] === $old && ( 'edit' === $op || 'a' === $item[1] ) ) {
				if ( 'unlink' === $op ) {
					continue;
				}
				$item[0] = TAKELC_Url::normalize( $to, $home_url );
			}
			$expect[] = implode( '|', $item );
		}
		$after = array();
		foreach ( self::addresses( $new, $home_url ) as $item ) {
			$after[] = implode( '|', $item );
		}
		$json = wp_json_encode( $new );
		// WordPress may filter the field for users who cannot post any HTML: never save more changes than the link.
		if ( $expect !== $after || ! is_string( $json ) || sanitize_meta( self::DATA, $json, 'post', get_post_type( $post_id ) ) !== $json ) {
			return new WP_Error( 'takelc_verify', 'Not safe.' );
		}
		return self::save( $post_id, $json ) ? $job['count'] : new WP_Error( 'takelc_save', 'Not saved.' );
	}

	/**
	 * Whether somebody has changes that this edit would hide, or that would bring the old address back.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private static function has_open_changes( $post_id ) {
		if ( function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $post_id ) ) {
			return true; // Another user has the page open.
		}
		$post     = get_post( $post_id );
		$autosave = wp_get_post_autosave( $post_id );
		return $post && $autosave && strtotime( $autosave->post_modified_gmt ) > strtotime( $post->post_modified_gmt );
	}

	/**
	 * Saves the elements the way Elementor's own "Replace URL" tool does (the field is written as it is, so nothing of
	 * a widget whose add-on is switched off gets lost), then refreshes what Elementor derives from them.
	 *
	 * @param int    $post_id Post id.
	 * @param string $json    Elements.
	 * @return bool
	 */
	private static function save( $post_id, $json ) {
		wp_save_post_revision( $post_id ); // The page as it was; Elementor adds its own fields to every revision.
		if ( ! update_metadata( 'post', $post_id, self::DATA, wp_slash( $json ) ) ) {
			return false;
		}
		$elementor = \Elementor\Plugin::$instance;
		delete_post_meta( $post_id, '_elementor_element_cache' );
		if ( 'elementor_library' === get_post_type( $post_id ) && isset( $elementor->files_manager ) ) {
			$elementor->files_manager->clear_cache(); // A template is shown, and cached, inside other pages.
		} elseif ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
		}
		$level = ob_get_level();
		try {
			$elementor->db->save_plain_text( $post_id ); // Updates the post: revision, caches and our own list follow.
		} catch ( \Throwable $e ) { // A widget failed while Elementor built the plain copy. The page itself is already changed.
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			clean_post_cache( $post_id );
			TAKELC_Scanner::index_post( $post_id );
		}
		return true;
	}

	/**
	 * Address and kind of every link, in document order.
	 *
	 * @param array  $elements Elements.
	 * @param string $home_url Site URL.
	 * @return array[] Each: array( url (normalised), kind ).
	 */
	private static function addresses( array $elements, $home_url ) {
		$out = array();
		foreach ( self::read( $elements ) as $item ) {
			$url = TAKELC_Url::normalize( $item[0], $home_url );
			if ( null !== $url ) {
				$out[] = array( $url, $item[1] );
			}
		}
		return $out;
	}

	/**
	 * Raw addresses of the elements: array( raw, kind, label ).
	 *
	 * @param array $elements Elements.
	 * @return array[]
	 */
	private static function read( array $elements ) {
		$job = array(
			'op'    => 'read',
			'found' => array(),
		);
		self::walk_elements( $elements, $job );
		return $job['found'];
	}

	/**
	 * Goes through a list of elements and their inner elements.
	 *
	 * @param array $elements Elements.
	 * @param array $job      What to do, and what was found or changed.
	 * @return array The elements, changed when the job says so.
	 */
	private static function walk_elements( array $elements, array &$job ) {
		foreach ( $elements as $i => $element ) {
			if ( ! is_array( $element ) || empty( $element['elType'] ) ) {
				continue;
			}
			$settings = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
			$shown    = self::shown_settings( $element, $settings );
			if ( null === $shown ) {
				continue; // Elementor shows nothing for it.
			}
			if ( $settings ) {
				$elements[ $i ]['settings'] = self::walk_settings( $settings, $shown, self::label( $settings, '' ), $job );
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$elements[ $i ]['elements'] = self::walk_elements( $element['elements'], $job );
			}
		}
		return $elements;
	}

	/**
	 * Settings of an element as Elementor uses them: null for a control that is switched off by another one.
	 *
	 * @param array $element  Element.
	 * @param array $settings Its settings.
	 * @return array|null Null when the element is not shown (its widget is not registered).
	 */
	private static function shown_settings( array $element, array $settings ) {
		$element['elements'] = array();
		try {
			$instance = \Elementor\Plugin::$instance->elements_manager->create_element_instance( $element );
			if ( ! $instance ) {
				return null;
			}
			foreach ( $settings as $value ) {
				if ( is_array( $value ) && isset( $value['$$type'] ) ) {
					return array(); // An element of the version 4 editor: it has no conditional controls.
				}
			}
			$shown = $settings ? $instance->get_active_settings() : array();
			return is_array( $shown ) ? $shown : array();
		} catch ( \Throwable $e ) {
			return array(); // An add-on failed: look at every setting.
		}
	}

	/**
	 * Goes through settings (of an element, a repeater row or a nested value).
	 *
	 * @param array  $settings Settings.
	 * @param array  $shown    The same settings as Elementor uses them.
	 * @param string $label    Text that names the links.
	 * @param array  $job      Job.
	 * @param string $kind     Kind of the addresses of a version 4 value.
	 * @return array
	 */
	private static function walk_settings( array $settings, array $shown, $label, array &$job, $kind = 'a' ) {
		$dynamic = isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ? $settings['__dynamic__'] : array();
		foreach ( $settings as $key => $value ) {
			if ( '__dynamic__' === $key || '__globals__' === $key || ! empty( $dynamic[ $key ] ) ) {
				continue; // The address comes from a dynamic tag, not from this value.
			}
			if ( array_key_exists( $key, $shown ) && null === $shown[ $key ] ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$settings[ $key ] = self::walk_html( $value, $job );
				continue;
			}
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( isset( $value['$$type'] ) ) {
				$settings[ $key ] = self::walk_typed( $value, $label, $job, $kind );
				continue;
			}
			if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
				$is_link                 = isset( $value['is_external'] ) || isset( $value['nofollow'] ) || ! isset( $value['id'] );
				$settings[ $key ]['url'] = self::walk_url( $value['url'], $is_link ? 'a' : 'img', $is_link ? $label : self::label( $value, $label ), $job );
				continue;
			}
			$settings[ $key ] = self::walk_settings( $value, isset( $shown[ $key ] ) && is_array( $shown[ $key ] ) ? $shown[ $key ] : array(), self::label( $value, $label ), $job, $kind );
		}
		return $settings;
	}

	/**
	 * A value of the version 4 editor: array( '$$type' => type, 'value' => … ).
	 *
	 * @param array  $value Value.
	 * @param string $label Text that names the links.
	 * @param array  $job   Job.
	 * @param string $kind  a | img.
	 * @return array
	 */
	private static function walk_typed( array $value, $label, array &$job, $kind ) {
		$type  = (string) $value['$$type'];
		$inner = isset( $value['value'] ) ? $value['value'] : null;
		if ( 'dynamic' === $type || ! empty( $value['disabled'] ) ) {
			return $value;
		}
		if ( 'url' === $type && is_string( $inner ) ) {
			$value['value'] = self::walk_url( $inner, $kind, $label, $job );
			return $value;
		}
		if ( is_string( $inner ) ) {
			$value['value'] = self::walk_html( $inner, $job );
			return $value;
		}
		if ( ! is_array( $inner ) ) {
			return $value;
		}
		$before         = isset( $job['count'] ) ? $job['count'] : 0;
		$value['value'] = self::walk_settings( $inner, array(), $label, $job, preg_match( '/^(image|svg|video)/', $type ) ? 'img' : $kind );
		if ( 'link' === $type && 'unlink' === $job['op'] && $job['count'] > $before ) {
			$value['value'] = null; // The editor stores a link that was taken off like this.
		}
		return $value;
	}

	/**
	 * One address.
	 *
	 * @param string $raw   Address as stored.
	 * @param string $kind  a | img.
	 * @param string $label Text that names it.
	 * @param array  $job   Job.
	 * @return string The address to store.
	 */
	private static function walk_url( $raw, $kind, $label, array &$job ) {
		if ( 'read' === $job['op'] ) {
			$job['found'][] = array( $raw, $kind, $label );
			return $raw;
		}
		if ( ( 'unlink' === $job['op'] && 'a' !== $kind ) || TAKELC_Url::normalize( $raw, $job['home'] ) !== $job['old'] ) {
			return $raw;
		}
		++$job['count'];
		return 'edit' === $job['op'] ? $job['to'] : '';
	}

	/**
	 * A text setting that may hold HTML (text editor, HTML widget, tabs).
	 *
	 * @param string $html Text.
	 * @param array  $job  Job.
	 * @return string
	 */
	private static function walk_html( $html, array &$job ) {
		if ( false === strpos( $html, '<' ) ) {
			return $html;
		}
		if ( 'read' === $job['op'] ) {
			$job['found'] = array_merge( $job['found'], TAKELC_Extractor::from_html( $html ) );
			return $html;
		}
		list( $html, $count ) = 'edit' === $job['op'] ? TAKELC_Editor::replace_in_html( $html, $job['old'], $job['to'], $job['home'] ) : TAKELC_Editor::unlink_in_html( $html, $job['old'], $job['home'] );
		$job['count']        += $count;
		return $html;
	}

	/**
	 * Text that names the links of some settings.
	 *
	 * @param array  $settings Settings.
	 * @param string $fallback Used when there is none.
	 * @return string
	 */
	private static function label( array $settings, $fallback ) {
		foreach ( self::LABELS as $key ) {
			$text = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
			while ( is_array( $text ) ) { // Version 4 values: value, or value > content > value.
				$text = isset( $text['value'] ) ? $text['value'] : ( isset( $text['content'] ) ? $text['content'] : '' );
			}
			$text = is_string( $text ) ? trim( wp_strip_all_tags( $text ) ) : '';
			if ( '' !== $text ) {
				return $text;
			}
		}
		return $fallback;
	}
}
