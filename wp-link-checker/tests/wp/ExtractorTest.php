<?php
final class ExtractorTest extends TAKELC_WPTestCase {

	private function urls( $content ) {
		return array_map(
			function ( $f ) {
				return $f[1] . ':' . $f[0];
			},
			TAKELC_Extractor::extract( $content, home_url() )
		);
	}

	public function test_classic_links_and_images() {
		$html = '<p><a href="https://example.com/a">First</a> and <img src="https://example.com/i.png" alt="pic"></p>';
		$this->assertSame( array( 'a:https://example.com/a', 'img:https://example.com/i.png' ), $this->urls( $html ) );
	}

	public function test_anchor_text_is_collected_and_cleaned() {
		$f = TAKELC_Extractor::extract( '<a href="https://example.com/a">  Hello   <strong>big</strong>
 world </a>', home_url() );
		$this->assertSame( 'Hello big world', $f[0][2] );
	}

	public function test_an_image_link_uses_the_alt_text() {
		$f = TAKELC_Extractor::extract( '<a href="https://example.com/a"><img src="https://example.com/i.png" alt="Logo"></a>', home_url() );
		$this->assertSame( 'Logo', $f[0][2] );
		$f = TAKELC_Extractor::extract( '<a href="https://example.com/a"><img src="https://example.com/i.png"></a>', home_url() );
		$this->assertSame( '[image]', $f[0][2] );
	}

	public function test_relative_internal_links_are_resolved() {
		$this->assertSame( array( 'a:' . home_url( '/about' ) ), $this->urls( '<a href="/about">About</a>' ) );
	}

	public function test_mail_phone_script_and_anchor_links_are_skipped() {
		$html = '<a href="mailto:a@b.com">m</a><a href="tel:123">t</a><a href="javascript:void(0)">j</a><a href="#top">top</a><a href="">e</a>';
		$this->assertSame( array(), $this->urls( $html ) );
	}

	public function test_the_same_address_is_listed_once() {
		$html = '<a href="https://example.com/a">1</a><a href="https://example.com/a#x">2</a><a href="https://EXAMPLE.com/a">3</a>';
		$this->assertCount( 1, $this->urls( $html ) );
	}

	public function test_a_link_and_an_image_with_the_same_address_are_two_entries() {
		$html = '<a href="https://example.com/x.png">dl</a><img src="https://example.com/x.png">';
		$this->assertCount( 2, $this->urls( $html ) );
	}

	public function test_entities_in_the_address_are_decoded() {
		$this->assertSame( array( 'a:https://example.com/?a=1&b=2' ), $this->urls( '<a href="https://example.com/?a=1&amp;b=2">x</a>' ) );
	}

	public function test_block_content_paragraph_button_and_image() {
		$content = '<!-- wp:paragraph --><p><a href="https://example.com/p">Para</a></p><!-- /wp:paragraph -->'
			. '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link" href="https://example.com/b">Click</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
			. '<!-- wp:image {"id":1} --><figure class="wp-block-image"><img src="https://example.com/pic.jpg" alt=""/></figure><!-- /wp:image -->';
		$this->assertSame( array( 'a:https://example.com/p', 'a:https://example.com/b', 'img:https://example.com/pic.jpg' ), $this->urls( $content ) );
	}

	public function test_block_attributes_navigation_link_and_cover() {
		$content = '<!-- wp:navigation-link {"label":"Docs","url":"https://example.com/docs","kind":"custom"} /-->'
			. '<!-- wp:cover {"url":"https://example.com/bg.jpg"} --><div class="wp-block-cover"></div><!-- /wp:cover -->';
		$found = $this->urls( $content );
		$this->assertContains( 'a:https://example.com/docs', $found );
		$this->assertContains( 'img:https://example.com/bg.jpg', $found );
		$f = TAKELC_Extractor::extract( $content, home_url() );
		$this->assertSame( 'Docs', $f[0][2] );
	}

	public function test_links_inside_nested_blocks() {
		$content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p><a href="https://example.com/deep">Deep</a></p><!-- /wp:paragraph --></div><!-- /wp:column --></div><!-- /wp:columns --></div><!-- /wp:group -->';
		$this->assertSame( array( 'a:https://example.com/deep' ), $this->urls( $content ) );
	}

	public function test_a_link_written_only_in_a_block_comment_is_not_taken_from_plain_text() {
		$this->assertSame( array(), $this->urls( '<!-- wp:paragraph --><p>See https://example.com/plain for details</p><!-- /wp:paragraph -->' ) );
	}

	public function test_empty_and_plain_content() {
		$this->assertSame( array(), $this->urls( '' ) );
		$this->assertSame( array(), $this->urls( '   ' ) );
		$this->assertSame( array(), $this->urls( 'Just text' ) );
	}

	public function test_broken_html_does_not_crash() {
		$this->assertSame( array( 'a:https://example.com/x' ), $this->urls( '<p><a href="https://example.com/x">unclosed <b>bold' ) );
	}

	public function test_non_latin_text_survives() {
		$f = TAKELC_Extractor::extract( '<a href="https://example.com/ar">مرحبا بالعالم</a>', home_url() );
		$this->assertSame( 'مرحبا بالعالم', $f[0][2] );
	}
}
