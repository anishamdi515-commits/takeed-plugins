<?php
/** Pages built with the real Elementor (installed by e2e/prepare-site.js). */
final class ElementorTest extends TAKELC_WPTestCase {

	const OLD = 'https://example.com/old';
	const NEW = 'https://example.com/new';

	protected function setUp(): void {
		parent::setUp();
		$this->assertTrue( TAKELC_Elementor::active(), 'this suite needs Elementor in the prepared site' );
	}

	protected function tearDown(): void {
		remove_all_filters( 'map_meta_cap' );
		parent::tearDown();
	}

	private function widget( $type, array $settings ) {
		return array( 'id' => substr( md5( $type . wp_json_encode( $settings ) ), 0, 7 ), 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array() );
	}

	private function url( $url ) {
		return array( 'url' => $url, 'is_external' => '', 'nofollow' => '', 'custom_attributes' => '' );
	}

	/** A published page saved by Elementor itself. */
	private function page( array $widgets, array $args = array() ) {
		$id  = $this->post( '', array_merge( array( 'post_type' => 'page', 'post_title' => 'Built page' ), $args ) );
		$doc = \Elementor\Plugin::$instance->documents->get( $id );
		$doc->set_is_built_with_elementor( true );
		$this->assertTrue( $doc->save( array( 'elements' => array( array( 'id' => 'c000001', 'elType' => 'container', 'settings' => array(), 'elements' => $widgets ) ) ) ) );
		return $id;
	}

	/** Writes the field directly (what an import, or a widget whose add-on was switched off later, leaves). */
	private function raw( $id, array $widgets ) {
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( array( array( 'id' => 'c000001', 'elType' => 'container', 'settings' => array(), 'elements' => $widgets ) ) ) ) );
		TAKELC_Scanner::index_post( $id );
	}

	private function data( $id ) {
		return json_decode( get_post_meta( $id, '_elementor_data', true ), true );
	}

	/** What a visitor gets. */
	private function html( $id ) {
		$no_cache = static function () {
			return 'disable'; // Otherwise some widgets come back as shortcodes that only a page view replaces.
		};
		add_filter( 'pre_option_elementor_element_cache_ttl', $no_cache );
		$html = \Elementor\Plugin::$instance->frontend->get_builder_content( $id );
		remove_filter( 'pre_option_elementor_element_cache_ttl', $no_cache );
		return $html;
	}

	private function change( $op, $to = '', $url = self::OLD ) {
		$link = $this->link( $url );
		$this->assertNotNull( $link, $url . ' is known' );
		return TAKELC_Admin::change_everywhere( $link, $op, $to );
	}

	public function test_links_images_and_rows_are_found_with_their_text() {
		$id    = $this->page(
			array(
				$this->widget( 'button', array( 'text' => 'Buy now', 'link' => $this->url( 'https://example.com/buy' ) ) ),
				$this->widget( 'text-editor', array( 'editor' => '<p>Read <a href="https://example.com/doc">the guide</a></p>' ) ),
				$this->widget( 'image', array( 'image' => array( 'url' => 'https://example.com/i.png', 'id' => '', 'alt' => 'Logo' ), 'link_to' => 'custom', 'link' => $this->url( 'https://example.com/from-image' ) ) ),
				$this->widget( 'icon-list', array( 'icon_list' => array( array( '_id' => 'r1', 'text' => 'First', 'link' => $this->url( 'https://example.com/row' ) ) ) ) ),
			)
		);
		$found = array();
		foreach ( TAKELC_Elementor::extract( $id, home_url() ) as $f ) {
			$found[ $f[0] ] = array( $f[1], $f[2] );
		}
		$this->assertSame( array( 'a', 'Buy now' ), $found['https://example.com/buy'] );
		$this->assertSame( array( 'a', 'the guide' ), $found['https://example.com/doc'] );
		$this->assertSame( array( 'img', 'Logo' ), $found['https://example.com/i.png'] );
		$this->assertSame( 'a', $found['https://example.com/from-image'][0] );
		$this->assertSame( array( 'a', 'First' ), $found['https://example.com/row'] );
		$this->assertNotNull( $this->link( 'https://example.com/row' ), 'saving in Elementor updates the list' );
	}

	public function test_what_visitors_do_not_see_is_not_reported() {
		$id = $this->page( array( $this->widget( 'heading', array( 'title' => 'Hi' ) ) ) );
		$this->raw(
			$id,
			array(
				// The link is still stored, but the image no longer links anywhere.
				$this->widget( 'image', array( 'image' => array( 'url' => 'https://example.com/i.png', 'id' => '' ), 'link_to' => 'none', 'link' => $this->url( 'https://example.com/hidden' ) ) ),
				// The address comes from a dynamic tag.
				$this->widget( 'button', array( 'text' => 'D', 'link' => $this->url( 'https://example.com/static' ), '__dynamic__' => array( 'link' => '[elementor-tag id="x" name="post-url" settings="%7B%7D"]' ) ) ),
				$this->widget( 'widget-of-a-missing-addon', array( 'link' => $this->url( 'https://example.com/missing' ) ) ),
			)
		);
		$this->assertSame( array( 'https://example.com/i.png' ), array_column( TAKELC_Elementor::extract( $id, home_url() ), 0 ) );
	}

	public function test_edit_changes_the_page_that_visitors_see() {
		$id     = $this->page(
			array(
				$this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ),
				$this->widget( 'text-editor', array( 'editor' => '<p title="a &amp; b">See <a class="x" href="https://example.com/old">docs</a> &ndash; é \\ "q"</p>' ) ),
				$this->widget( 'icon-list', array( 'icon_list' => array( array( '_id' => 'r1', 'text' => 'Row', 'link' => $this->url( self::OLD ) ) ) ) ),
				$this->widget( 'button', array( 'text' => 'Keep', 'link' => $this->url( 'https://example.com/old-but-other' ) ) ),
			)
		);
		$before = $this->data( $id );
		$this->assertSame( 3, substr_count( $this->html( $id ), 'href="https://example.com/old"' ) );
		update_post_meta( $id, '_elementor_element_cache', 'stale' );

		$this->assertSame( array( 'done' => 1, 'failed' => 0, 'open' => 0 ), $this->change( 'edit', self::NEW ) );

		$html = $this->html( $id );
		$this->assertStringNotContainsString( 'href="https://example.com/old"', $html );
		$this->assertSame( 3, substr_count( $html, 'href="https://example.com/new"' ) );
		$this->assertStringContainsString( 'https://example.com/old-but-other', $html );
		$expected = json_decode( str_replace( array( 'example.com\/old"', 'example.com\/old\"' ), array( 'example.com\/new"', 'example.com\/new\"' ), wp_json_encode( $before ) ), true );
		$this->assertSame( $expected, $this->data( $id ), 'nothing but the address changed' );
		$this->assertStringContainsString( self::NEW, get_post( $id )->post_content, 'the plain copy follows' );
		$this->assertSame( '', get_post_meta( $id, '_elementor_element_cache', true ), 'the cached HTML is dropped' );
		$this->assertNull( $this->link( self::OLD ) );
		$this->assertNotNull( $this->link( self::NEW ) );
	}

	public function test_the_previous_version_can_be_restored() {
		$id = $this->page( array( $this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ) ) );
		$this->change( 'edit', self::NEW );
		$old = null;
		foreach ( wp_get_post_revisions( $id ) as $rev ) {
			if ( false !== strpos( (string) get_post_meta( $rev->ID, '_elementor_data', true ), 'example.com\/old' ) ) {
				$old = $rev->ID;
				break;
			}
		}
		$this->assertNotNull( $old, 'a revision holds the page as it was' );
		wp_restore_post_revision( $old );
		$this->assertStringContainsString( self::OLD, $this->html( $id ) );
	}

	public function test_a_widget_of_a_missing_addon_is_kept() {
		$id      = $this->page( array( $this->widget( 'heading', array( 'title' => 'Hi' ) ) ) );
		$missing = $this->widget( 'widget-of-a-missing-addon', array( 'secret' => 'keep me', 'link' => $this->url( 'https://example.com/m' ) ) );
		$this->raw( $id, array( $this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ), $missing ) );
		$this->assertSame( 1, $this->change( 'edit', self::NEW )['done'] );
		$this->assertSame( $missing, $this->data( $id )[0]['elements'][1] );
	}

	public function test_unlink_keeps_the_text_and_the_image() {
		$id = $this->page(
			array(
				$this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ),
				$this->widget( 'text-editor', array( 'editor' => '<p>See <a href="https://example.com/old">docs</a>.</p>' ) ),
				$this->widget( 'image', array( 'image' => array( 'url' => self::OLD, 'id' => '' ) ) ),
			)
		);
		$this->assertSame( 1, $this->change( 'unlink' )['done'] );
		$html = $this->html( $id );
		$this->assertStringNotContainsString( 'href="https://example.com/old"', $html );
		$this->assertStringContainsString( 'Buy', $html );
		$this->assertStringContainsString( '<p>See docs.</p>', $html );
		$this->assertStringContainsString( 'src="https://example.com/old"', $html );
	}

	public function test_a_page_with_an_unpublished_draft_is_left_alone() {
		$id = $this->page( array( $this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ) ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified' => '2026-01-01 00:00:00', 'post_modified_gmt' => '2026-01-01 00:00:00' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$this->assertIsInt( wp_create_post_autosave( array( 'post_ID' => $id, 'post_title' => 'Built page', 'post_content' => 'draft', 'post_excerpt' => '', 'post_type' => 'page' ) ) );
		$this->assertSame( array( 'done' => 0, 'failed' => 1, 'open' => 1 ), $this->change( 'edit', self::NEW ) );
		$this->assertStringContainsString( self::OLD, $this->html( $id ) );
		$this->assertStringContainsString( 'unpublished changes', TAKELC_Admin::message( 'edited_open', 0, '1' )[1] );
		$this->assertStringNotContainsString( 'unpublished changes', TAKELC_Admin::message( 'edited', 0, '1' )[1] );
	}

	public function test_a_page_open_in_another_editor_is_left_alone() {
		$id   = $this->page( array( $this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ) ) );
		$user = wp_insert_user( array( 'user_login' => 'takelc_ed_' . wp_generate_password( 5, false ), 'user_pass' => 'x', 'role' => 'editor' ) );
		require_once ABSPATH . 'wp-admin/includes/post.php';
		update_post_meta( $id, '_edit_lock', time() . ':' . $user );
		$this->assertSame( 1, $this->change( 'edit', self::NEW )['open'] );
		$this->assertStringContainsString( self::OLD, $this->html( $id ) );
		wp_delete_user( $user );
	}

	public function test_without_the_right_to_post_any_html_nothing_else_is_filtered_away() {
		$plain  = $this->page( array( $this->widget( 'button', array( 'text' => 'Buy', 'link' => $this->url( self::OLD ) ) ) ) );
		$script = $this->page( array( $this->widget( 'html', array( 'html' => '<script>var a = 1;</script><a href="https://example.com/old">x</a>' ) ) ) );
		$before = get_post_meta( $script, '_elementor_data', true );
		add_filter( 'map_meta_cap', static function ( $caps, $cap ) {
			return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
		}, 10, 2 );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$r = $this->change( 'edit', self::NEW );
		$this->assertStringContainsString( self::NEW, $this->html( $plain ) );
		$after = get_post_meta( $script, '_elementor_data', true );
		// Elementor versions differ in what they filter: either the page is untouched or only the address changed.
		$this->assertContains( $after, array( $before, str_replace( 'example.com\/old', 'example.com\/new', $before ) ) );
		$this->assertStringContainsString( '<script>var a = 1;', $after );
		$this->assertSame( 2, $r['done'] + $r['failed'] );
	}

	public function test_a_post_that_does_not_use_elementor_is_read_from_its_content() {
		$id = $this->post( '<p><a href="https://example.com/old">x</a></p>' );
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( array( array( 'id' => 'c000001', 'elType' => 'container', 'settings' => array(), 'elements' => array( $this->widget( 'button', array( 'text' => 'B', 'link' => $this->url( 'https://example.com/unused' ) ) ) ) ) ) ) ) );
		TAKELC_Scanner::index_post( $id );
		$this->assertNull( $this->link( 'https://example.com/unused' ) );
		$this->assertSame( 1, $this->change( 'edit', self::NEW )['done'] );
		$this->assertStringContainsString( self::NEW, get_post( $id )->post_content );
	}

	public function test_a_link_that_only_the_old_copy_holds_is_dropped_from_the_list() {
		$id = $this->page( array( $this->widget( 'heading', array( 'title' => 'Hi' ) ) ) );
		TAKELC_DB::sync_instances( 'post', $id, '', array( array( self::OLD, 'a', 'x' ) ), time() );
		$this->assertSame( array( 'done' => 0, 'failed' => 0, 'open' => 0 ), $this->change( 'edit', self::NEW ) );
		$this->assertNull( $this->link( self::OLD ) );
	}

	public function test_a_version_4_heading_link() {
		if ( ! \Elementor\Plugin::$instance->widgets_manager->get_widget_types( 'e-heading' ) ) {
			$this->markTestSkipped( 'this Elementor has no version 4 elements' );
		}
		$id   = $this->page( array( $this->widget( 'heading', array( 'title' => 'Hi' ) ) ) );
		$link = static function ( $url ) {
			return array( '$$type' => 'link', 'value' => array( 'destination' => array( '$$type' => 'url', 'value' => $url ), 'isTargetBlank' => null ) );
		};
		$this->raw( $id, array( $this->widget( 'e-heading', array( 'title' => array( '$$type' => 'string', 'value' => 'New heading' ), 'link' => $link( self::OLD ) ) ) ) );
		$this->assertSame( array( array( self::OLD, 'a', 'New heading' ) ), TAKELC_Elementor::extract( $id, home_url() ) );
		$this->assertSame( 1, $this->change( 'edit', self::NEW )['done'] );
		$this->assertSame( $link( self::NEW ), $this->data( $id )[0]['elements'][0]['settings']['link'] );
		$this->assertStringContainsString( self::NEW, $this->html( $id ) );
		$this->assertSame( 1, $this->change( 'unlink', '', self::NEW )['done'] );
		$html = $this->html( $id );
		$this->assertStringNotContainsString( self::NEW, $html );
		$this->assertStringContainsString( 'New heading', $html );
	}
}
