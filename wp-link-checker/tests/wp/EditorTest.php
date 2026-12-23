<?php
final class EditorTest extends TAKELC_WPTestCase {

	private function old() {
		return 'https://example.com/old';
	}

	public function test_replace_in_classic_content_changes_only_the_address() {
		$before = '<p class="x">Read <a   href="https://example.com/old" target="_blank"  rel="noopener">this</a> now.</p>';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( str_replace( 'https://example.com/old', 'https://example.com/new', $before ), $r['content'] );
	}

	public function test_replace_in_a_block_keeps_the_block_comments() {
		$before = '<!-- wp:paragraph --><p><a href="https://example.com/old">Link</a></p><!-- /wp:paragraph -->';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $r['content'] );
		$this->assertStringContainsString( '<!-- /wp:paragraph -->', $r['content'] );
		$this->assertStringContainsString( 'href="https://example.com/new"', $r['content'] );
		$this->assertCount( 1, parse_blocks( $r['content'] ) );
	}

	public function test_replace_changes_every_occurrence_and_images() {
		$before = '<p><a href="https://example.com/old">a</a></p><p><a href="https://example.com/old#x">b</a></p><p><img src="https://example.com/old"></p>';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertSame( 3, $r['count'] );
		$this->assertStringNotContainsString( '/old', $r['content'] );
	}

	public function test_replace_leaves_other_links_alone() {
		$before = '<p><a href="https://example.com/old">a</a> <a href="https://example.com/keep">b</a></p>';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertStringContainsString( 'href="https://example.com/keep"', $r['content'] );
	}

	public function test_replace_without_a_match_returns_the_content_untouched() {
		$before = '<!-- wp:paragraph --><p><a href="https://example.com/other">x</a></p><!-- /wp:paragraph -->';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertSame( 0, $r['count'] );
		$this->assertSame( $before, $r['content'], 'byte for byte, nothing is re-serialised' );
	}

	public function test_replace_a_relative_internal_link() {
		$before = '<a href="/old-page">x</a>';
		$r      = TAKELC_Editor::replace_url( $before, home_url( '/old-page' ), '/new-page', home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( '<a href="/new-page">x</a>', $r['content'] );
	}

	public function test_replace_in_block_attributes() {
		$before = '<!-- wp:navigation-link {"label":"Docs","url":"https://example.com/old","kind":"custom"} /-->';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( 'https://example.com/new', parse_blocks( $r['content'] )[0]['attrs']['url'] );
	}

	public function test_replace_address_with_an_ampersand() {
		$before = '<a href="https://example.com/old">x</a>';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/n?a=1&b=2', home_url() );
		$this->assertSame( 'https://example.com/n?a=1&b=2', TAKELC_Extractor::extract( $r['content'], home_url() )[0][0] );
	}

	public function test_replace_in_nested_blocks() {
		$before = '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p><a href="https://example.com/old">x</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		$r      = TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/new', home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertStringContainsString( '<div class="wp-block-group">', $r['content'] );
	}

	public function test_unlink_keeps_the_text() {
		$before = '<p>Read <a href="https://example.com/old">this page</a> now.</p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertSame( '<p>Read this page now.</p>', $r['content'] );
	}

	public function test_unlink_keeps_inline_markup_and_images() {
		$before = '<p><a href="https://example.com/old"><strong>Bold</strong> <img src="https://example.com/i.png" alt="i"></a></p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( '<p><strong>Bold</strong> <img src="https://example.com/i.png" alt="i"></p>', $r['content'] );
	}

	public function test_unlink_only_removes_the_matching_anchor() {
		$before = '<p><a href="https://example.com/keep">A</a> <a href="https://example.com/old">B</a> <a href="https://example.com/keep2">C</a></p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( '<p><a href="https://example.com/keep">A</a> B <a href="https://example.com/keep2">C</a></p>', $r['content'] );
	}

	public function test_unlink_every_occurrence() {
		$before = '<p><a href="https://example.com/old">A</a> and <a href="https://example.com/old">B</a></p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( 2, $r['count'] );
		$this->assertSame( '<p>A and B</p>', $r['content'] );
	}

	public function test_unlink_handles_a_greater_than_sign_inside_an_attribute() {
		$before = '<p><a title="a > b" href="https://example.com/old">X</a></p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( '<p>X</p>', $r['content'] );
	}

	public function test_unlink_handles_uppercase_and_single_quotes() {
		$before = "<p><A HREF='https://example.com/old'>X</A></p>";
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( '<p>X</p>', $r['content'] );
	}

	public function test_unlink_in_a_block_keeps_the_comments() {
		$before = '<!-- wp:paragraph --><p>See <a href="https://example.com/old">here</a>.</p><!-- /wp:paragraph -->';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( '<!-- wp:paragraph --><p>See here.</p><!-- /wp:paragraph -->', $r['content'] );
	}

	public function test_unlink_a_button_keeps_the_label() {
		$before = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link" href="https://example.com/old">Buy</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( 1, $r['count'] );
		$this->assertStringContainsString( 'Buy', $r['content'] );
		$this->assertStringNotContainsString( 'href', $r['content'] );
		$this->assertStringContainsString( '<!-- wp:button -->', $r['content'] );
	}

	public function test_unlink_without_a_match_returns_the_content_untouched() {
		$before = '<p><a href="https://example.com/other">x</a></p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( 0, $r['count'] );
		$this->assertSame( $before, $r['content'] );
	}

	public function test_an_unclosed_anchor_is_left_alone() {
		$before = '<p><a href="https://example.com/old">never closed</p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( $before, $r['content'] );
	}

	public function test_text_that_only_looks_like_a_tag_is_not_an_anchor() {
		$before = '<p>3 <abbr title="x">abc</abbr> and <a href="https://example.com/old">link</a></p>';
		$r      = TAKELC_Editor::unlink_url( $before, $this->old(), home_url() );
		$this->assertSame( '<p>3 <abbr title="x">abc</abbr> and link</p>', $r['content'] );
	}

	public function test_visible_text_is_identical_after_every_edit() {
		$before = '<!-- wp:paragraph --><p>Hello <a href="https://example.com/old">world</a>, <em>again</em>.</p><!-- /wp:paragraph -->';
		foreach ( array( TAKELC_Editor::unlink_url( $before, $this->old(), home_url() ), TAKELC_Editor::replace_url( $before, $this->old(), 'https://example.com/n', home_url() ) ) as $r ) {
			$this->assertSame( 'Hello world, again.', trim( wp_strip_all_tags( $r['content'] ) ) );
		}
	}
}
