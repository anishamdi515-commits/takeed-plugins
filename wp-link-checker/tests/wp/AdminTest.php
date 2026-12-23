<?php
final class AdminTest extends TAKELC_WPTestCase {

	protected function setUp(): void {
		parent::setUp();
		add_filter(
			'wp_die_handler',
			function () {
				return function ( $message ) {
					throw new RuntimeException( 'wp_die: ' . ( is_string( $message ) ? wp_strip_all_tags( $message ) : 'error' ) );
				};
			}
		);
		$_POST = $_REQUEST = array();
	}

	protected function tearDown(): void {
		$_POST = $_REQUEST = array();
		remove_all_filters( 'wp_die_handler' );
		parent::tearDown();
	}

	private function submit( $link_id, $do, array $extra = array(), $nonce = true ) {
		$_POST    = array_merge( array( 'takelc_id' => (string) $link_id, 'takelc_do' => $do, 'takelc_tab' => 'broken' ), $extra );
		$_REQUEST = $_POST;
		if ( $nonce ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'takelc_link_' . $link_id );
			$_POST['_wpnonce']    = $_REQUEST['_wpnonce'];
		}
		TAKELC_Admin::handle_link();
	}

	private function content( $post_id ) {
		return get_post( $post_id )->post_content;
	}

	public function test_every_action_needs_a_valid_nonce() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$id = $this->link( 'https://example.com/a' )['id'];
		$this->expectException( RuntimeException::class );
		$this->submit( $id, 'ignore', array(), false );
	}

	public function test_every_action_needs_the_capability() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$id   = $this->link( 'https://example.com/a' )['id'];
		$user = wp_insert_user( array( 'user_login' => 'takelc_sub_' . wp_generate_password( 5, false ), 'user_pass' => 'x', 'role' => 'subscriber' ) );
		wp_set_current_user( $user );
		try {
			$this->submit( $id, 'ignore' );
			$this->fail( 'a subscriber must not be allowed' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		$this->assertSame( '0', (string) TAKELC_DB::get( $id )['ignored'] );
		wp_delete_user( $user );
	}

	public function test_a_nonce_made_for_another_link_is_refused() {
		$this->post( '<a href="https://example.com/a">x</a><a href="https://example.com/b">y</a>' );
		$a = $this->link( 'https://example.com/a' )['id'];
		$b = $this->link( 'https://example.com/b' )['id'];
		$_POST = $_REQUEST = array( 'takelc_id' => (string) $b, 'takelc_do' => 'ignore', '_wpnonce' => wp_create_nonce( 'takelc_link_' . $a ) );
		$this->expectException( RuntimeException::class );
		TAKELC_Admin::handle_link();
	}

	public function test_mark_as_not_broken_and_stop_ignoring() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$id = $this->link( 'https://example.com/a' )['id'];
		$this->submit( $id, 'ignore' );
		$this->assertSame( '1', (string) TAKELC_DB::get( $id )['ignored'] );
		$this->assertSame( 1, TAKELC_DB::counts()['ignored'] );
		$this->submit( $id, 'unignore' );
		$row = TAKELC_DB::get( $id );
		$this->assertSame( '0', (string) $row['ignored'] );
		$this->assertLessThanOrEqual( time(), strtotime( $row['next_check'] . ' UTC' ), 'it is checked again soon' );
	}

	public function test_recheck_runs_a_check() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		$id = $this->link( 'https://example.com/a' )['id'];
		$this->submit( $id, 'recheck' );
		$this->assertSame( 'ok', TAKELC_DB::get( $id )['status'] );
	}

	public function test_edit_url_changes_every_post_and_keeps_a_revision() {
		$p1 = $this->post( '<!-- wp:paragraph --><p><a href="https://example.com/old">One</a></p><!-- /wp:paragraph -->' );
		$p2 = $this->post( '<p>Two <a href="https://example.com/old">link</a> and <a href="https://example.com/keep">keep</a></p>' );
		$id = $this->link( 'https://example.com/old' )['id'];
		$this->submit( $id, 'edit', array( 'takelc_new' => 'https://example.com/new' ) );
		$this->assertStringContainsString( 'href="https://example.com/new"', $this->content( $p1 ) );
		$this->assertStringContainsString( 'href="https://example.com/new"', $this->content( $p2 ) );
		$this->assertStringContainsString( 'href="https://example.com/keep"', $this->content( $p2 ) );
		$this->assertStringNotContainsString( '/old', $this->content( $p1 ) . $this->content( $p2 ) );
		$this->assertNotEmpty( wp_get_post_revisions( $p1 ), 'WordPress keeps the previous version' );
		$this->assertNull( $this->link( 'https://example.com/old' ), 'the old address is gone from the list' );
		$this->assertNotNull( $this->link( 'https://example.com/new' ), 'the new address will be checked' );
	}

	public function test_edit_url_rejects_unsafe_or_empty_addresses() {
		$p  = $this->post( '<a href="https://example.com/old">x</a>' );
		$id = $this->link( 'https://example.com/old' )['id'];
		foreach ( array( '', 'javascript:alert(1)', 'data:text/html,x', 'mailto:a@b.com', '   ' ) as $bad ) {
			$r = TAKELC_Admin::change_everywhere( TAKELC_DB::get( $id ), 'edit', $bad );
			$this->assertTrue( is_wp_error( $r ), "'$bad'" );
		}
		$this->assertStringContainsString( 'example.com/old', $this->content( $p ) );
	}

	public function test_unlink_removes_the_link_everywhere_but_keeps_the_text() {
		$p1 = $this->post( '<p>See <a href="https://example.com/old">the guide</a>.</p>' );
		$p2 = $this->post( '<!-- wp:paragraph --><p><a href="https://example.com/old">Guide</a></p><!-- /wp:paragraph -->' );
		$id = $this->link( 'https://example.com/old' )['id'];
		$this->submit( $id, 'unlink' );
		$this->assertSame( '<p>See the guide.</p>', $this->content( $p1 ) );
		$this->assertSame( '<!-- wp:paragraph --><p>Guide</p><!-- /wp:paragraph -->', $this->content( $p2 ) );
		$this->assertNull( $this->link( 'https://example.com/old' ) );
	}

	public function test_a_user_who_cannot_edit_a_post_does_not_change_it() {
		$mine   = $this->post( '<a href="https://example.com/old">m</a>' );
		$theirs = $this->post( '<a href="https://example.com/old">t</a>', array( 'post_author' => 1 ) );
		$id     = $this->link( 'https://example.com/old' )['id'];
		// An editor of the site would be allowed; a user without edit rights is not: simulate with a capability filter.
		add_filter(
			'user_has_cap',
			function ( $caps, $cap, $args ) use ( $theirs ) {
				if ( isset( $args[0], $args[2] ) && 'edit_post' === $args[0] && (int) $args[2] === $theirs ) {
					return array_merge( $caps, array( 'edit_posts' => false, 'edit_others_posts' => false, 'edit_published_posts' => false ) );
				}
				return $caps;
			},
			10,
			3
		);
		$r = TAKELC_Admin::change_everywhere( TAKELC_DB::get( $id ), 'edit', 'https://example.com/new' );
		$this->assertSame( 1, $r['done'] + $r['failed'] - $r['failed'] );
		$this->assertStringContainsString( '/new', $this->content( $mine ) );
		$this->assertStringContainsString( '/old', $this->content( $theirs ), 'a post the user cannot edit is left alone' );
		$this->assertSame( 1, $r['failed'] );
		remove_all_filters( 'user_has_cap' );
	}

	public function test_edit_and_unlink_in_a_menu_and_a_widget() {
		$menu = wp_create_nav_menu( 'Takelc menu ' . wp_generate_password( 4, false ) );
		$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Ext', 'menu-item-url' => 'https://example.com/old', 'menu-item-status' => 'publish', 'menu-item-type' => 'custom' ) );
		$old  = get_option( 'widget_text' );
		update_option( 'widget_text', array( 7 => array( 'title' => '', 'text' => '<p>W <a href="https://example.com/old">link</a></p>' ), '_multiwidget' => 1 ) );
		$id = $this->link( 'https://example.com/old' )['id'];
		$r  = TAKELC_Admin::change_everywhere( TAKELC_DB::get( $id ), 'edit', 'https://example.com/new' );
		$this->assertSame( 2, $r['done'] );
		$this->assertSame( 'https://example.com/new', get_post_meta( $item, '_menu_item_url', true ) );
		$this->assertStringContainsString( 'example.com/new', get_option( 'widget_text' )[7]['text'] );
		// Unlink: the widget text loses the link; a menu item cannot be "unlinked" and is reported as failed.
		$new_id = $this->link( 'https://example.com/new' )['id'];
		$r      = TAKELC_Admin::change_everywhere( TAKELC_DB::get( $new_id ), 'unlink', '' );
		$this->assertSame( 1, $r['done'] );
		$this->assertSame( 1, $r['failed'] );
		$this->assertSame( '<p>W link</p>', get_option( 'widget_text' )[7]['text'] );
		wp_delete_post( $item, true );
		wp_delete_nav_menu( $menu );
		false === $old ? delete_option( 'widget_text' ) : update_option( 'widget_text', $old );
	}

	public function test_unknown_link_id_is_reported_not_fatal() {
		$this->submit( 999999, 'ignore' );
		$this->assertTrue( true );
	}

	public function test_the_admin_screen_renders_tabs_and_rows_escaped() {
		$this->post( '<a href="https://example.com/<script>alert(1)</script>">&lt;b&gt;x</a>', array( 'post_title' => 'A <b>bold</b> title' ) );
		$this->post( '<a href="https://example.com/gone">Gone</a>' );
		TAKELC_DB::update_link( $this->link( 'https://example.com/gone' )['id'], array( 'status' => 'broken', 'http_code' => 404, 'fail_days' => 3 ) );
		$_GET = array( 'tab' => 'broken' );
		ob_start();
		TAKELC_Admin::render();
		$html = ob_get_clean();
		$_GET = array();
		foreach ( array( 'Broken (1)', 'Redirects (0)', 'Blocked by site (0)', 'All (', 'Settings', 'https://example.com/gone', 'Recheck', 'Mark as not broken', 'Unlink', 'Edit URL', 'only after it failed on three different days' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertDoesNotMatchRegularExpression( '/upgrade|premium|pro version/i', $html, 'no upsell' );
	}

	public function test_the_blocked_tab_explains_itself() {
		$this->post( '<a href="https://example.com/b">x</a>' );
		TAKELC_DB::update_link( $this->link( 'https://example.com/b' )['id'], array( 'status' => 'blocked', 'http_code' => 403 ) );
		$_GET = array( 'tab' => 'blocked' );
		ob_start();
		TAKELC_Admin::render();
		$html = ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'never reported as broken', $html );
		$this->assertStringContainsString( 'https://example.com/b', $html );
	}

	public function test_the_settings_tab_renders() {
		$_GET = array( 'tab' => 'settings' );
		ob_start();
		TAKELC_Admin::render();
		$html = ob_get_clean();
		$_GET = array();
		foreach ( array( 'takelc_settings[post_types][]', 'takelc_settings[skip]', 'takelc_settings[frequency]', 'takelc_settings[email]', 'option_page' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html, $needle );
		}
	}

	public function test_the_dashboard_widget_shows_the_counts() {
		$this->post( '<a href="https://example.com/a">x</a>' );
		TAKELC_DB::update_link( $this->link( 'https://example.com/a' )['id'], array( 'status' => 'broken' ) );
		ob_start();
		TAKELC_Admin::dashboard_widget();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Broken</a>: <strong>1</strong>', $html );
	}

	public function test_weekly_email_only_when_there_are_broken_links() {
		$sent = array();
		add_filter(
			'pre_wp_mail',
			function ( $null, $atts ) use ( &$sent ) {
				$sent[] = $atts;
				return true;
			},
			10,
			2
		);
		$this->post( '<a href="https://example.com/a">x</a>' );
		$this->assertFalse( TAKELC_Mailer::send_digest(), 'nothing broken: no e-mail' );
		TAKELC_DB::update_link( $this->link( 'https://example.com/a' )['id'], array( 'status' => 'broken' ) );
		$this->assertTrue( TAKELC_Mailer::send_digest() );
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'https://example.com/a', $sent[0]['message'] );
		$this->assertStringContainsString( 'Test post', $sent[0]['message'] );
		update_option( TAKELC_Settings::OPTION, array_merge( TAKELC_Settings::defaults(), array( 'email' => 0 ) ) );
		$this->assertFalse( TAKELC_Mailer::send_digest(), 'switched off' );
		$this->assertCount( 1, $sent );
		remove_all_filters( 'pre_wp_mail' );
	}

	public function test_scheduling_registers_the_jobs_in_the_chosen_backend() {
		add_filter( 'takelc_use_action_scheduler', '__return_false' );
		TAKELC_Scheduler::clear();
		TAKELC_Scheduler::ensure();
		$this->assertNotFalse( wp_next_scheduled( TAKELC_Scheduler::HOOK ) );
		$this->assertNotFalse( wp_next_scheduled( TAKELC_Scheduler::MAIL ) );
		$schedules = wp_get_schedules();
		$this->assertSame( 900, $schedules['takelc_15min']['interval'] );
		TAKELC_Scheduler::soon();
		$this->assertNotFalse( wp_next_scheduled( TAKELC_Scheduler::HOOK, array( 'soon' ) ) );
		TAKELC_Scheduler::clear();
		$this->assertFalse( wp_next_scheduled( TAKELC_Scheduler::HOOK ) );
		remove_all_filters( 'takelc_use_action_scheduler' );
		TAKELC_Scheduler::ensure();
	}

	public function test_action_scheduler_is_used_when_present() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not installed in this WordPress.' );
		}
		add_filter( 'takelc_use_action_scheduler', '__return_true' );
		TAKELC_Scheduler::clear();
		TAKELC_Scheduler::ensure();
		$this->assertTrue( as_has_scheduled_action( TAKELC_Scheduler::HOOK, null, TAKELC_Scheduler::GROUP ) );
		$this->assertFalse( wp_next_scheduled( TAKELC_Scheduler::HOOK ), 'not in WP-Cron at the same time' );
		TAKELC_Scheduler::clear();
		remove_all_filters( 'takelc_use_action_scheduler' );
		TAKELC_Scheduler::ensure();
	}

	public function test_the_plugin_header_and_text_domain() {
		$data = get_plugin_data( TAKELC_FILE );
		$this->assertSame( 'Takeed Link Checker', $data['Name'] );
		$this->assertSame( 'takeed-link-checker', $data['TextDomain'] );
		$this->assertSame( '6.4', $data['RequiresWP'] );
		$this->assertSame( '7.4', $data['RequiresPHP'] );
		$this->assertSame( TAKELC_VERSION, $data['Version'] );
	}

	public function test_both_tables_exist_with_the_planned_indexes() {
		global $wpdb;
		$this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', TAKELC_DB::links() ) ) );
		$this->assertNotEmpty( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', TAKELC_DB::instances() ) ) );
		$this->assertSame( TAKELC_DB::VERSION, get_option( TAKELC_DB::VERSION_OPTION ) );
	}
}
