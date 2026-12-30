<?php
/**
 * Finds the links of the site (posts, menus, widgets) in small steps.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Discovery. Never touches the network and never runs on a page view: it is called by the batch runner and when
 * an item is saved.
 */
final class TAKELC_Scanner {

	const OPTION         = 'takelc_scan';
	const POSTS_PER_STEP = 25;
	const WIDGET_OPTIONS = array(
		'widget_text'        => 'text',
		'widget_custom_html' => 'content',
		'widget_block'       => 'content',
	);

	/**
	 * Hooks that keep the list up to date when content changes.
	 */
	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted_post' ) );
		add_action( 'wp_update_nav_menu_item', array( __CLASS__, 'on_menu_item' ), 20, 2 );
		foreach ( array_keys( self::WIDGET_OPTIONS ) as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'index_widgets' ) );
		}
	}

	/**
	 * A post was saved.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( $post && 'nav_menu_item' === $post->post_type ) {
			return; // Handled by on_menu_item().
		}
		self::index_post( $post_id );
	}

	/**
	 * A post was deleted.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_deleted_post( $post_id ) {
		TAKELC_DB::delete_instances( 'post', $post_id );
		TAKELC_DB::delete_instances( 'menu', $post_id );
	}

	/**
	 * A menu item was saved.
	 *
	 * @param int $menu_id Menu id (unused).
	 * @param int $item_id Menu item id.
	 */
	public static function on_menu_item( $menu_id, $item_id ) {
		unset( $menu_id );
		self::index_menu_item( $item_id );
	}

	/**
	 * Records the links of one post (or forgets them when it is not scanned).
	 *
	 * @param int $post_id Post id.
	 */
	public static function index_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, TAKELC_Settings::post_types(), true ) ) {
			TAKELC_DB::delete_instances( 'post', $post_id );
			return;
		}
		$found = TAKELC_Elementor::is_built( $post_id ) ? TAKELC_Elementor::extract( $post_id, home_url() ) : TAKELC_Extractor::extract( $post->post_content, home_url() );
		TAKELC_DB::sync_instances( 'post', $post_id, '', $found, TAKELC_Clock::now() );
	}

	/**
	 * Records the address of a custom-link menu item.
	 *
	 * @param int $item_id Menu item id.
	 */
	public static function index_menu_item( $item_id ) {
		$item = get_post( $item_id );
		$url  = $item ? (string) get_post_meta( $item_id, '_menu_item_url', true ) : '';
		if ( ! $item || 'nav_menu_item' !== $item->post_type || 'custom' !== get_post_meta( $item_id, '_menu_item_type', true ) || '' === $url ) {
			TAKELC_DB::delete_instances( 'menu', $item_id );
			return;
		}
		$norm  = TAKELC_Url::normalize( $url, home_url() );
		$found = null === $norm ? array() : array( array( $norm, 'a', (string) $item->post_title ) );
		TAKELC_DB::sync_instances( 'menu', $item_id, '', $found, TAKELC_Clock::now() );
	}

	/**
	 * Records the links of every custom-link menu item.
	 */
	public static function index_menus() {
		for ( $page = 1; $page <= 5; $page++ ) { // At most 500 menu items.
			$q = new WP_Query(
				array(
					'post_type'              => 'nav_menu_item',
					'post_status'            => 'publish',
					'posts_per_page'         => 100,
					'paged'                  => $page,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $q->posts as $item_id ) {
				self::index_menu_item( $item_id );
			}
			if ( count( $q->posts ) < 100 ) {
				break;
			}
		}
	}

	/**
	 * Records the links of the text, custom HTML and block widgets.
	 */
	public static function index_widgets() {
		TAKELC_DB::delete_instances( 'widget', 0 );
		foreach ( self::WIDGET_OPTIONS as $option => $field ) {
			$widgets = get_option( $option, array() );
			foreach ( is_array( $widgets ) ? $widgets : array() as $key => $widget ) {
				if ( ! is_array( $widget ) || empty( $widget[ $field ] ) || ! is_string( $widget[ $field ] ) ) {
					continue;
				}
				TAKELC_DB::sync_instances( 'widget', 0, $option . ':' . $key, TAKELC_Extractor::extract( $widget[ $field ], home_url() ), TAKELC_Clock::now() );
			}
		}
	}

	/**
	 * Scan state.
	 *
	 * @return array phase (idle|posts|menus|widgets), last_id, next_cycle.
	 */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'phase'      => 'idle',
				'last_id'    => 0,
				'next_cycle' => 0,
			),
			is_array( $s ) ? $s : array()
		);
	}

	/**
	 * Does one small step of the discovery cycle (at most POSTS_PER_STEP posts).
	 *
	 * @param int $now Timestamp.
	 * @return string The phase that ran.
	 */
	public static function step( $now ) {
		$s = self::state();
		if ( 'idle' === $s['phase'] ) {
			if ( $now < (int) $s['next_cycle'] ) {
				return 'idle';
			}
			$s['phase']   = 'posts';
			$s['last_id'] = 0;
		}
		$ran = $s['phase'];
		if ( 'posts' === $s['phase'] ) {
			$ids = self::posts_after( (int) $s['last_id'] );
			foreach ( $ids as $id ) {
				self::index_post( $id );
				$s['last_id'] = $id;
			}
			if ( count( $ids ) < self::POSTS_PER_STEP ) {
				$s['phase'] = 'menus';
			}
		} elseif ( 'menus' === $s['phase'] ) {
			self::index_menus();
			$s['phase'] = 'widgets';
		} elseif ( 'widgets' === $s['phase'] ) {
			self::index_widgets();
			TAKELC_DB::cleanup_orphans();
			$s['phase']      = 'idle';
			$s['next_cycle'] = $now + max( 1, (int) TAKELC_Settings::get( 'frequency' ) ) * DAY_IN_SECONDS;
		}
		update_option( self::OPTION, $s, false );
		return $ran;
	}

	/**
	 * Restarts discovery from the beginning at the next step.
	 */
	public static function restart() {
		update_option(
			self::OPTION,
			array(
				'phase'      => 'idle',
				'last_id'    => 0,
				'next_cycle' => 0,
			),
			false
		);
	}

	/**
	 * Ids of the next scanned posts after an id.
	 *
	 * @param int $after Last id handled.
	 * @return int[]
	 */
	private static function posts_after( $after ) {
		$types = TAKELC_Settings::post_types();
		if ( ! $types ) {
			return array();
		}
		$where = static function ( $sql ) use ( $after ) {
			global $wpdb;
			return $sql . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
		};
		add_filter( 'posts_where', $where );
		$q = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'posts_per_page'         => self::POSTS_PER_STEP,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
				'ignore_sticky_posts'    => true,
			)
		);
		remove_filter( 'posts_where', $where );
		return array_map( 'intval', $q->posts );
	}
}
