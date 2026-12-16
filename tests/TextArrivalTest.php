<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Line_Buffer;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Options;

class TextArrivalTest extends TestCase {
	public function test_unmatched_format_close_preserves_text(): void {
		$line = new WP_Experimental_HTML_Renderer_Line_Buffer();
		$line->append_text( 'Before' );
		$line->release_format();
		$line->append_text( ' and after' );

		$this->assertSame( 'Before and after', $line->flush( new WP_Experimental_HTML_Renderer_Options() ) );
	}

	#[DataProvider( 'examples' )]
	public function test_text_arrival( string $html, string $expected ): void {
		$this->assertSame( $expected, wp_html_to_markdown( $html ) );
	}

	public static function examples(): array {
		$link = '<a href="https://example.org">';
		return array(
			'heading inside link' => array(
				$link . '<h2>Heading</h2></a>',
				"## [Heading](https://example.org)\n",
			),
			'link inside heading' => array(
				'<h2>' . $link . 'Heading</a></h2>',
				"## [Heading](https://example.org)\n",
			),
			'text either side of a block' => array(
				$link . 'Before<h2><b>Heading</b></h2>After</a> Outside',
				"[Before](https://example.org)\n\n## [**Heading**](https://example.org)\n\n[After](https://example.org) Outside",
			),
			'implicit closers' => array( $link . '<h2>Heading', "## [Heading](https://example.org)\n" ),
			'anchor without href' => array( '<b>one<a name="two">two</a>three</b>', '**onetwothree**' ),
			'whitespace alone' => array( 'A<b>&#32;</b>B', 'A B' ),
			'empty scope' => array( $link . " \n <em></em> </a>", '' ),
			'ordinary and nonbreaking spaces' => array( '<b>one</b>&#32;<i>two</i>&nbsp;', "**one** _two_\u{a0}" ),
			'preformatted indentation' => array( "<pre>\n    a<br>  b</pre>", "    ```\n        a\n      b\n    ```\n" ),
			'decorative inline image' => array( 'A<b><img src="/x"></b>B', 'AB' ),
			'decorative image before text' => array( $link . '<img src="/x"></a>B', 'B' ),
			'linked image without alt' => array( $link . '<img src="/x"></a>', '[![](/x)](https://example.org)' ),
			'linked image at byte zero' => array( $link . '<img src="/x" alt="Photo"></a>', '[![Photo](/x)](https://example.org)' ),
			'break does not consume a closer' => array( $link . 'a<br>b</a>', "[a\nb](https://example.org)" ),
			'format edges' => array( '<b>one </b><em>two</em>', '**one** _two_' ),
			'separators stay outside links' => array( $link . 'a<hr>b</a>', "[a](https://example.org)\n\n---\n\n[b](https://example.org)" ),
		);
	}

	public function test_many_empty_scopes_and_text_tokens(): void {
		$html = '<strong>' . str_repeat( '<i></i>x<span>y</span>', 2000 ) . '</strong>';
		$this->assertSame( '**' . str_repeat( 'xy', 2000 ) . '**', wp_html_to_markdown( $html ) );
	}

	public function test_deeply_nested_formats(): void {
		$html = str_repeat( '<b>', 90 ) . 'word' . str_repeat( '</b>', 90 );
		$this->assertSame( '**word**', wp_html_to_markdown( $html ) );
	}

	public function test_long_lived_anchor(): void {
		$html = '<a href="https://example.org">' . str_repeat( "<p>one</p>\n", 1000 ) . '</a>';
		$this->assertSame( implode( "\n\n", array_fill( 0, 1000, '[one](https://example.org)' ) ), wp_html_to_markdown( $html ) );
	}
}
