<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Format_Generic;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Format_Link;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Line_Buffer;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Options;

class TextArrivalTest extends TestCase {
	public function test_unmatched_format_close_preserves_text(): void {
		$line = new WP_Experimental_HTML_Renderer_Line_Buffer();
		$line->append_text( 'Before' );
		$line->release_format();
		$line->append_text( ' and after' );

		$this->assertSame( 'Before and after', $line->flush( new WP_Experimental_HTML_Renderer_Options(), allow_wrapping: false ) );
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
			'paragraph spacing after an image' => array(
				'<p><img src=x alt=A><br><br></p><p>After</p>',
				"![A](x)\n\nAfter",
			),
			'breaks inside an image link' => array(
				'<p>' . $link . '<img src=x alt=A><br><br></a></p><p>After</p>',
				"[![A](x)](https://example.org)\n\nAfter",
			),
			'linked image preserves formatting and attributes' => array(
				$link . '<b><br><img src=x alt=" A B " title="The photo"><br></b></a>',
				'[**![ A B ](x "The photo")**](https://example.org)',
			),
			'list item starts at its image' => array(
				'<ul><li><br><img src=x alt=A></li></ul>',
				' * ![A](x)',
			),
			'quoted image without a description' => array(
				'<blockquote><br>' . $link . '<img src=x alt=""><br></a></blockquote>',
				'> [![](x)](https://example.org)',
			),
			'heading retains breaks around its image' => array(
				'<h2><br><img src=x alt=A><br><br></h2>',
				"## ⏎ ![A](x)⏎ ⏎\n",
			),
			'break does not consume a closer' => array( $link . 'a<br>b</a>', "[a\nb](https://example.org)" ),
			'break after a bold image' => array(
				'<h2><b><img src=x alt=A><br></b></h2>',
				"## **![A](x)**⏎\n",
			),
			'breaks after nested emphasis' => array(
				'<h2><b><i>B</i><br><br></b>C</h2>',
				"## **_B_**⏎ ⏎ C\n",
			),
			'break after inline code' => array(
				'<h2><em><code>A</code><br></em>B</h2>',
				"## _`A`_⏎ B\n",
			),
			'break crosses both closing delimiters' => array(
				'<h2><em><b>A<br></b></em>B</h2>',
				"## _**A**_⏎ B\n",
			),
			'nonbreaking space after a nested format' => array(
				'<s><b>A</b>&nbsp;</s>B',
				"~~**A**~~\u{00A0}B",
			),
			'nonbreaking space alone cannot support delimiters' => array(
				'A<strong><em>&nbsp;</em></strong>B<s>&nbsp;&nbsp;</s>C',
				"A\u{00A0}B\u{00A0}\u{00A0}C",
			),
			'nonbreaking space can label a link or code' => array(
				$link . '<b>&nbsp;</b></a> <code>&nbsp;</code>',
				"[\u{00A0}](https://example.org) `\u{00A0}`",
			),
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

	public function test_many_completed_groups_inside_one_link(): void {
		$html     = '<a href="https://example.org">' . str_repeat( '<strong>a</strong> <em>b</em> ', 1000 ) . '</a>';
		$expected = '[' . rtrim( str_repeat( '**a** _b_ ', 1000 ) ) . '](https://example.org)';
		$this->assertSame( $expected, wp_html_to_markdown( $html ) );
	}

	public function test_many_completed_links_in_one_code_span(): void {
		$html     = '<code>' . str_repeat( 'x<a href="https://example.org">y</a>', 1000 ) . 'z</code>';
		$expected = str_repeat( '`x`[`y`](https://example.org)', 1000 ) . '`z`';
		$this->assertSame( $expected, wp_html_to_markdown( $html ) );
	}

	public function test_flush_preserves_an_open_link_inside_code(): void {
		$line    = new WP_Experimental_HTML_Renderer_Line_Buffer();
		$options = new WP_Experimental_HTML_Renderer_Options();
		$line->require_format( new WP_Experimental_HTML_Renderer_Format_Generic( 'monospacing' ) );
		$line->require_format( new WP_Experimental_HTML_Renderer_Format_Link( 'https://example.org' ) );
		$line->append_text( 'one' );
		$this->assertSame( '[`one`](https://example.org)', $line->flush( $options, allow_wrapping: false ) );
		$line->release_format();
		$line->append_text( 'two' );
		$line->release_format();
		$this->assertSame( '[`one`](https://example.org)`two`', $line->flush( $options, allow_wrapping: false ) );
	}

	public function test_flush_preserves_a_still_open_link(): void {
		$line    = new WP_Experimental_HTML_Renderer_Line_Buffer();
		$options = new WP_Experimental_HTML_Renderer_Options();
		$line->require_format( new WP_Experimental_HTML_Renderer_Format_Link( 'https://example.org' ) );
		$line->append_text( 'one' );
		$this->assertSame( '[one](https://example.org)', $line->flush( $options, allow_wrapping: false ) );
		$line->append_text( ' two' );
		$line->release_format();
		$this->assertSame( '[one two](https://example.org)', $line->flush( $options, allow_wrapping: false ) );
	}

	public function test_long_lived_anchor(): void {
		$html = '<a href="https://example.org">' . str_repeat( "<p>one</p>\n", 1000 ) . '</a>';
		$this->assertSame( implode( "\n\n", array_fill( 0, 1000, '[one](https://example.org)' ) ), wp_html_to_markdown( $html ) );
	}
}
