<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Options;

class PreformattedTest extends TestCase {
	#[DataProvider( 'examples' )]
	public function test_preserves_content_and_boundaries( string $html, string $expected ): void {
		$this->assertSame( $expected, wp_html_to_markdown( $html ) );
	}

	public static function examples(): array {
		return array(
			'nested pre keeps following text' => array(
				'<pre>a<pre>b</pre>c</pre><p>After</p>',
				"```\na\nb\nc\n```\n\nAfter",
			),
			'sibling divs keep both texts' => array(
				'<pre><div>a</div><div>b</div></pre>',
				"```\na\nb\n```\n",
			),
			'paragraph boundaries combine with their containers' => array(
				'<pre>a<div><p>b</p></div>c</pre>',
				"```\na\n\nb\n\nc\n```\n",
			),
			'explicit newline precedes the block boundary' => array(
				"<pre>a\n<div>b</div>c</pre>",
				"```\na\n\nb\nc\n```\n",
			),
			'explicit break separates block boundaries' => array(
				'<pre>a<div><br></div>b</pre>',
				"```\na\n\n\nb\n```\n",
			),
			'explicit breaks remain separate' => array(
				'<pre>a<br><br>b</pre>',
				"```\na\n\nb\n```\n",
			),
			'empty blocks combine their boundaries' => array(
				'<pre>a<div></div><p></p><div></div>b</pre>',
				"```\na\n\nb\n```\n",
			),
			'empty edge blocks add no newlines' => array(
				'<pre><div></div>a<div></div></pre>',
				"```\na\n```\n",
			),
			'hidden blocks add no boundary' => array(
				'<pre>a<div hidden><pre>hidden</pre></div>b</pre>',
				"```\nab\n```\n",
			),
			'nested headings become literal text' => array(
				'<pre>a<h2>b</h2>c</pre>',
				"```\na\nb\nc\n```\n",
			),
			'nested quotes and lists retain their text' => array(
				'<pre>a<blockquote>b</blockquote><ul><li>c</li><li>d</li></ul>e</pre>',
				"```\na\nb\nc\nd\ne\n```\n",
			),
			'thematic break retains the literal separator' => array(
				'<pre>a<hr>b</pre>',
				"```\na\n---\nb\n```\n",
			),
			'language survives nested pre' => array(
				'<pre><code class="language-php">a<pre>b</pre>c</code></pre>',
				"```php\na\nb\nc\n```\n",
			),
			'virtual pre closers retain every text' => array(
				'<pre>a<div>b<pre>c',
				"```\na\nb\nc\n```\n",
			),
			'pre indentation and unicode remain literal' => array(
				"<pre>\tα<div>  β</div>γ</pre>",
				"```\n\tα\n  β\nγ\n```\n",
			),
			'literal fence leaves the following paragraph outside the block' => array(
				"<pre>first\n```\n# example</pre><p>After</p>",
				"````\nfirst\n```\n# example\n````\n\nAfter",
			),
			'longest possible closer determines both fences' => array(
				"<pre class=\"language-php\">```\n   ````` \t\n````</pre>",
				"``````php\n```\n   ````` \t\n````\n``````\n",
			),
			'backticks within text or indented four spaces cannot close a fence' => array(
				"<pre>x```\n````php\n    `````</pre>",
				"```\nx```\n````php\n    `````\n```\n",
			),
			'decoded carriage returns can delimit a closing fence' => array(
				'<pre>a&#13;```&#13;b</pre>',
				"````\na\n```\nb\n````\n",
			),
			'heading div preserves surrounding text' => array(
				'<h3>A<div>B</div>C</h3><p>After</p>',
				"### A⏎ B⏎ C\n\nAfter",
			),
			'heading paragraph uses two boundaries' => array(
				'<h2>A<p>B</p>C</h2>',
				"## A⏎ ⏎ B⏎ ⏎ C\n",
			),
			'heading pre uses inline code' => array(
				'<h2>Before<pre>x<br>y</pre>After</h2>',
				"## Before⏎ `x⏎ y`⏎ After\n",
			),
			'heading pre begins with a break' => array(
				'<h2>A<pre><br>x</pre>B</h2>',
				"## A⏎ `⏎ x`⏎ B\n",
			),
			'heading pre begins with a preserved line feed' => array(
				"<h2>A<pre>\n\nx</pre>B</h2>",
				"## A⏎ `⏎ x`⏎ B\n",
			),
			'heading pre containing a break alone' => array(
				'<h2><pre><br></pre></h2>',
				"## ⏎\n",
			),
			'empty inline formats around a leading break' => array(
				'<h2><pre><b><a href="https://example.org"><code><br></code></a></b>x</pre></h2>',
				"## `⏎ x`\n",
			),
			'heading pre break separates markup boundaries' => array(
				'<h2><pre>a<div><br></div>b</pre></h2>',
				"## `a⏎ ⏎ ⏎ b`\n",
			),
			'image after pre does not activate empty bold' => array(
				'<h2><pre><b><br></b></pre><img src=x alt=A></h2>',
				"## ⏎ ⏎ ![A](x)\n",
			),
			'image after pre does not activate an empty link' => array(
				'<h2><pre><a href="https://example.org"><br></a></pre><img src=x alt=""></h2>',
				"## ⏎ ⏎ ![](x)\n",
			),
			'image activates its own link only' => array(
				'<h2><a href="https://example.org"><img src=x alt=""></a><pre><em><br></em></pre></h2>',
				"## [![](x)](https://example.org)⏎ ⏎\n",
			),
			'heading pre preserves code padding' => array(
				"<h2><pre> x\n</pre></h2>",
				"## `  x⏎  `\n",
			),
			'heading pre selects backticks from literal text' => array(
				'<h2><pre>`x`<br>y</pre></h2>',
				"## `` `x`⏎ y ``\n",
			),
			'heading nested pre shares monospacing' => array(
				'<h2><pre>a<pre>b</pre>c</pre></h2>',
				"## `a⏎ b⏎ c`\n",
			),
			'heading nested blocks retain their contents' => array(
				'<h2>A<blockquote>B</blockquote><ul><li>C</li><li>D</li></ul>E</h2>',
				"## A⏎ B⏎ C⏎ D⏎ E\n",
			),
			'heading thematic break preserves surrounding text' => array(
				'<h2>A<hr>B</h2>',
				"## A⏎ ---⏎ B\n",
			),
			'inner heading closer does not close the owner' => array(
				'<h2>A<div><h2>B</h2>C</div>D</h2>',
				"## A⏎ B⏎ C⏎ D\n",
			),
			'implicit heading close starts another heading' => array(
				'<h1>A<h2>B</h2>C',
				"# A\n\n## B\n\nC",
			),
			'virtual heading closers preserve nested pre' => array(
				'<h2>A<pre>B',
				"## A⏎ `B`\n",
			),
			'heading explicit breaks survive' => array(
				'<h2>A<br><br>B</h2>',
				"## A⏎ ⏎ B\n",
			),
			'heading trailing break survives' => array(
				'<h2>A<br></h2>',
				"## A⏎\n",
			),
			'heading containing only a break survives' => array(
				'<h2><br></h2>',
				"## ⏎\n",
			),
			'heading hidden block does not split text' => array(
				'<h2>A<div hidden><pre>hidden</pre></div>B</h2>',
				"## AB\n",
			),
			'heading empty format stays empty' => array(
				'<h2><b><br></b>B</h2>',
				"## ⏎ B\n",
			),
			'heading break stays outside emphasis closer' => array(
				'<h2><em>A<br></em>B</h2>',
				"## _A_⏎ B\n",
			),
			'heading formatting crosses pre boundaries' => array(
				'<h2><b>A<pre>B</pre>C</b></h2>',
				"## **A⏎ `B`⏎ C**\n",
			),
			'heading break before image' => array(
				'<h2><br><img src=x alt=A></h2>',
				"## ⏎ ![A](x)\n",
			),
			'heading code includes literal image description' => array(
				'<h2><pre><img src=x alt="a`b"></pre></h2>',
				"## ``⌊a`b⌉``\n",
			),
			'raw pre retains alternative text' => array(
				'<pre>A<img src=x alt=B><img src=y alt="">C</pre>',
				"```\nA⌊B⌉C\n```\n",
			),
			'paragraph still trims trailing space and break' => array(
				'<p><strong>A</strong> B<br><br></p>',
				'**A** B',
			),
			'heading links inside code remain links' => array(
				'<h2><pre>a<a href="https://example.org">b</a>c</pre></h2>',
				"## `a`[`b`](https://example.org)`c`\n",
			),
			'anchor survives heading and pre' => array(
				'<a href="https://example.org"><h2>A<pre>B</pre>C</h2>D</a>',
				"## [A⏎ `B`⏎ C](https://example.org)\n\n[D](https://example.org)",
			),
			'anchor resumes after separate heading and code blocks' => array(
				'<a href="https://example.org">A<h3>B</h3><pre>C</pre>D</a>',
				"[A](https://example.org)\n\n### [B](https://example.org)\n\n```\nC\n```\n\n[D](https://example.org)",
			),
			'empty blocks leave no separator' => array(
				'<p>Before</p><h2></h2><pre><br></pre><p>After</p>',
				"Before\n\nAfter",
			),
			'heading stays inside its quote' => array(
				'<blockquote>Before<h2>A<div>B</div></h2>After</blockquote><p>End</p>',
				"> Before\n> \n> ## A⏎ B\n> \n> After\n\nEnd",
			),
			'list continues after pre' => array(
				'<ul><li><pre>x</pre></li><li>After</li></ul><p>End</p>',
				" * ```\n   x\n   ```\n   \n * After\n\nEnd",
			),
			'quoted list supplies the only prefix before the fence and code' => array(
				"<blockquote><ol><li><pre class=\"language-php\">    a\n\tb</pre></li><li>Next</li></ol></blockquote><p>After</p>",
				">  1. ```php\n>         a\n>     \tb\n>     ```\n>     \n>  2. Next\n\nAfter",
			),
			'row with no text still owns its separators' => array(
				'<table><tr><td></td></tr></table><p>After</p>',
				"|  |\n| --- |\n|  |\n\nAfter",
			),
			'quoted code keeps its lines after a table' => array(
				'<table><tr><th>A<th>B<tr><td><blockquote><pre>first<br>second</pre></blockquote><td>49</table><p>After</p>',
				"| A   | B |\n| --- | --- |\n|     | 49 |\n\n> ```\n> first\n> second\n> ```\n> \n\nAfter",
			),
		);
	}

	public function test_fence_inherits_external_indent_without_wrapping(): void {
		$options                 = new WP_Experimental_HTML_Renderer_Options();
		$options->indent         = array( '> ' );
		$options->soft_line_wrap = 4;
		$this->assertSame(
			"> ```\n>   a long line\n> ```\n",
			wp_html_to_markdown( '<pre>  a long line</pre>', $options ),
		);
	}

	public function test_each_heading_level_uses_the_same_degradation(): void {
		for ( $level = 1; $level <= 6; ++$level ) {
			$html = "<h{$level}>A<div>B</div><pre>C<br>D</pre>E</h{$level}>";
			$this->assertSame(
				str_repeat( '#', $level ) . " A⏎ B⏎ `C⏎ D`⏎ E\n",
				wp_html_to_markdown( $html ),
			);
		}
	}

	public function test_many_empty_blocks_share_one_boundary(): void {
		$html = '<pre>a' . str_repeat( '<div></div>', 2000 ) . 'b</pre>';
		$this->assertSame( "```\na\nb\n```\n", wp_html_to_markdown( $html ) );
	}

	public function test_deeply_nested_pre_keeps_one_code_block(): void {
		$html = str_repeat( '<pre>', 90 ) . 'word' . str_repeat( '</pre>', 90 );
		$this->assertSame( "```\nword\n```\n", wp_html_to_markdown( $html ) );
	}
}
