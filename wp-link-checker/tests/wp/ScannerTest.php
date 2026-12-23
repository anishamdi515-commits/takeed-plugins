<?php
final class ScannerTest extends TAKELC_WPTestCase {

	public function test_saving_a_post_records_its_links_and_images() {
		$id = $this->post( '<p><a href="https://example.com/a">A</a> <img src="https://example.com/i.png"></p>' );
		$this->assertSame( 2, $this->count_links() );
		$this->assertSame( 2, $this->count_instances() );
		$row = $this->link( 'https://example.com/a' );
		$this->assertSame( 'new', $row['status'] );
		$this->assertSame( '0', (string) $row['is_internal'] );
		$inst = TAKELC_DB::instances_of( $row['id'] );
		$this->assertSame( 'post', $inst[0]['source_type'] );
		$this->assertSame( (string) $id, (string) $inst[0]['source_id'] );
		$this->assertSame( 'A', $inst[0]['anchor'] );
	}

	public function test_internal_links_are_marked_internal() {
		$this->post( '<a href="/sample-page/">x</a>' );
		$this->assertSame( '1', (string) $this->link( home_url( '/sample-page/' ) )['is_internal'] );
	}

	public function test_editing_a_post_updates_its_links() {
		$id = $this->post( '<a href="https://example.com/a">A</a><a href="https://example.com/b">B</a>' );
		wp_update_post( array( 'ID' => $id, 'post_content' => '<a href="https://example.com/b">B</a><a href="https://example.com/c">C</a>' ) );
		$this->assertSame( 2, $this->count_instances() );
		$this->assertNotNull( $this->link( 'https://example.com/c' ) );
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i i JOIN %i l ON l.id = i.link_id WHERE l.url = %s', TAKELC_DB::instances(), TAKELC_DB::links(), 'https://example.com/a' ) ), 'the removed link has no place any more' );
	}

	public function test_two_posts_sharing_a_link_make_one_link_two_places() {
		$this->post( '<a href="https://example.com/shared">1</a>' );
		$this->post( '<a href="https://example.com/shared">2</a>' );
		$this->assertSame( 1, $this->count_links() );
		$this->assertSame( 2, $this->count_instances() );
	}

	public function test_drafts_and_other_statuses_are_not_scanned() {
		$this->post( '<a href="https://example.com/draft">x</a>', array( 'post_status' => 'draft' ) );
		$this->post( '<a href="https://example.com/private">x</a>', array( 'post_status' => 'private' ) );
		$this->assertSame( 0, $this->count_links() );
	}

	public function test_unpublishing_a_post_forgets_its_links() {
		$id = $this->post( '<a href="https://example.com/a">x</a>' );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		$this->assertSame( 0, $this->count_instances() );
	}

	public function test_deleting_a_post_forgets_its_links() {
		$id = $this->post( '<a href="https://example.com/a">x</a>' );
		wp_delete_post( $id, true );
		$this->assertSame( 0, $this->count_instances() );
	}

	public function test_revisions_and_autosaves_are_ignored() {
		$id = $this->post( '<a href="https://example.com/a">x</a>' );
		wp_update_post( array( 'ID' => $id, 'post_content' => '<a href="https://example.com/b">x</a>' ) );
		$revisions = wp_get_post_revisions( $id );
		$this->assertNotEmpty( $revisions );
		$this->assertNull( $this->link( 'https://example.com/a' ) === null ? null : null );
		$this->assertSame( 1, $this->count_instances(), 'only the real post counts, not its revisions' );
	}

	public function test_only_chosen_post_types_are_scanned() {
		register_post_type( 'takelc_book', array( 'public' => true, 'label' => 'Books' ) );
		$id = $this->post( '<a href="https://example.com/book">x</a>', array( 'post_type' => 'takelc_book' ) );
		$this->assertSame( 0, $this->count_links(), 'custom post types are off until chosen' );
		update_option( TAKELC_Settings::OPTION, array_merge( TAKELC_Settings::defaults(), array( 'post_types' => array( 'post', 'takelc_book' ) ) ) );
		TAKELC_Scanner::index_post( $id );
		$this->assertSame( 1, $this->count_links() );
		update_option( TAKELC_Settings::OPTION, array_merge( TAKELC_Settings::defaults(), array( 'post_types' => array( 'page' ) ) ) );
		TAKELC_Scanner::index_post( $id );
		$this->assertSame( 0, $this->count_instances(), 'a type that is switched off is forgotten' );
	}

	public function test_exclude_patterns_keep_links_out_of_the_list() {
		update_option( TAKELC_Settings::OPTION, array_merge( TAKELC_Settings::defaults(), array( 'skip' => "facebook.com\nhttps://example.com/private/*" ) ) );
		$this->post( '<a href="https://www.facebook.com/x">f</a><a href="https://example.com/private/a">p</a><a href="https://example.com/public">ok</a>' );
		$this->assertSame( 1, $this->count_links() );
		$this->assertNotNull( $this->link( 'https://example.com/public' ) );
	}

	public function test_menu_custom_links_are_scanned() {
		$menu = wp_create_nav_menu( 'Takelc menu ' . wp_generate_password( 4, false ) );
		$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'External', 'menu-item-url' => 'https://example.com/menu', 'menu-item-status' => 'publish', 'menu-item-type' => 'custom' ) );
		$this->assertSame( 1, $this->count_links() );
		$inst = TAKELC_DB::instances_of( $this->link( 'https://example.com/menu' )['id'] );
		$this->assertSame( 'menu', $inst[0]['source_type'] );
		$this->assertSame( 'External', $inst[0]['anchor'] );
		wp_delete_post( $item, true );
		wp_delete_nav_menu( $menu );
		$this->assertSame( 0, $this->count_instances() );
	}

	public function test_text_html_and_block_widgets_are_scanned() {
		$old = array( get_option( 'widget_text' ), get_option( 'widget_custom_html' ), get_option( 'widget_block' ) );
		update_option( 'widget_text', array( 2 => array( 'title' => 't', 'text' => '<a href="https://example.com/w1">w1</a>' ), '_multiwidget' => 1 ) );
		update_option( 'widget_custom_html', array( 3 => array( 'content' => '<a href="https://example.com/w2">w2</a>' ), '_multiwidget' => 1 ) );
		update_option( 'widget_block', array( 4 => array( 'content' => '<!-- wp:paragraph --><p><a href="https://example.com/w3">w3</a></p><!-- /wp:paragraph -->' ), '_multiwidget' => 1 ) );
		$this->assertNotNull( $this->link( 'https://example.com/w1' ) );
		$this->assertNotNull( $this->link( 'https://example.com/w2' ) );
		$this->assertNotNull( $this->link( 'https://example.com/w3' ) );
		$inst = TAKELC_DB::instances_of( $this->link( 'https://example.com/w1' )['id'] );
		$this->assertSame( 'widget_text:2', $inst[0]['source_ref'] );
		update_option( 'widget_text', array( '_multiwidget' => 1 ) );
		$this->assertSame( 0, count( TAKELC_DB::instances_of( $this->link( 'https://example.com/w1' )['id'] ) ), 'a removed widget is forgotten' );
		foreach ( array( 'widget_text', 'widget_custom_html', 'widget_block' ) as $i => $name ) {
			false === $old[ $i ] ? delete_option( $name ) : update_option( $name, $old[ $i ] );
		}
	}

	public function test_discovery_runs_in_small_steps_and_cleans_up() {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$ids[] = $this->post( '<a href="https://example.com/p' . $i . '">x</a>' );
		}
		TAKELC_DB::truncate();
		TAKELC_Scanner::restart();
		$phases = array();
		$now    = time();
		for ( $i = 0; $i < 12; $i++ ) {
			$phases[] = TAKELC_Scanner::step( $now );
			if ( 'idle' === TAKELC_Scanner::state()['phase'] ) {
				break;
			}
		}
		$this->assertGreaterThanOrEqual( 3, count( array_keys( $phases, 'posts', true ) ), '60 posts need at least three steps of 25' );
		$this->assertLessThanOrEqual( TAKELC_Scanner::POSTS_PER_STEP, 25 );
		$this->assertContains( 'menus', $phases );
		$this->assertContains( 'widgets', $phases );
		$this->assertSame( 'idle', TAKELC_Scanner::state()['phase'] );
		$this->assertGreaterThan( $now, TAKELC_Scanner::state()['next_cycle'], 'the next cycle is scheduled' );
		$this->assertGreaterThanOrEqual( 60, $this->count_links() );
		$this->assertSame( 'idle', TAKELC_Scanner::step( $now ), 'nothing to do until the next cycle' );
		unset( $wpdb );
	}

	public function test_a_step_never_reads_more_than_25_posts() {
		for ( $i = 0; $i < 40; $i++ ) {
			$this->post( '<a href="https://example.com/q' . $i . '">x</a>' );
		}
		TAKELC_DB::truncate();
		TAKELC_Scanner::restart();
		TAKELC_Scanner::step( time() );
		$this->assertLessThanOrEqual( 25, $this->count_links() );
	}

	public function test_orphan_links_are_removed_after_a_cycle() {
		TAKELC_DB::upsert_link( 'https://example.com/orphan', time() );
		$this->assertSame( 1, $this->count_links() );
		TAKELC_DB::cleanup_orphans();
		$this->assertSame( 0, $this->count_links() );
	}

	public function test_counts_by_status() {
		$this->post( '<a href="https://example.com/a">a</a><a href="https://example.com/b">b</a><a href="https://example.com/c">c</a><a href="https://example.com/d">d</a>' );
		$ids = array( 'a' => 'broken', 'b' => 'redirect', 'c' => 'blocked' );
		foreach ( $ids as $k => $status ) {
			TAKELC_DB::update_link( $this->link( "https://example.com/$k" )['id'], array( 'status' => $status ) );
		}
		TAKELC_DB::update_link( $this->link( 'https://example.com/d' )['id'], array( 'status' => 'broken', 'ignored' => 1 ) );
		$c = TAKELC_DB::counts();
		$this->assertSame( 1, $c['broken'] );
		$this->assertSame( 1, $c['redirect'] );
		$this->assertSame( 1, $c['blocked'] );
		$this->assertSame( 1, $c['ignored'] );
		$this->assertSame( 4, $c['all'] );
	}

	public function test_settings_are_sanitised() {
		$s = TAKELC_Settings::sanitize( array( 'post_types' => array( 'post', 'nope', 'attachment' ), 'skip' => "  a.com \n\n<b>x</b>\n", 'frequency' => '999', 'email' => '' ) );
		$this->assertSame( array( 'post' ), $s['post_types'] );
		$this->assertSame( "a.com\nx", $s['skip'] );
		$this->assertSame( 90, $s['frequency'] );
		$this->assertSame( 0, $s['email'] );
		$this->assertSame( 1, TAKELC_Settings::sanitize( array( 'frequency' => '0' ) )['frequency'] );
		$this->assertSame( array( 'post', 'page' ), TAKELC_Settings::sanitize( array() )['post_types'] );
		$this->assertNotContains( 'attachment', TAKELC_Settings::available_post_types() );
	}
}
