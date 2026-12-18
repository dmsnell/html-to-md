<?php

use PHPUnit\Framework\TestCase;
use WordPress\Experiments\HtmlToMarkdown\WP_Experimental_HTML_Renderer_Options;

class TableAlignmentTest extends TestCase {
	public function test_long_link_does_not_expand_other_rows(): void {
		$url  = 'https://example.org/' . str_repeat( 'part/', 2048 );
		$html = '<table><tr><th>Key<th>Middle<th>Last<tr><td><a href="' . $url . '">Title</a><td>m<td>end';
		$html .= str_repeat( '<tr><td>x<td>m<td>end', 200 ) . '</table><p>After</p>';

		$expected  = "| Key | Middle | Last |\n| --- | --- | --- |\n";
		$expected .= '| [Title](' . $url . ') | m      | end |';
		$expected .= str_repeat( "\n| x | m | end |", 200 ) . "\n\nAfter";

		foreach ( array( 'syntax', 'presentation' ) as $mode ) {
			$options                 = new WP_Experimental_HTML_Renderer_Options();
			$options->display_mode   = $mode;
			$options->soft_line_wrap = 4;
			$this->assertSame( $expected, wp_html_to_markdown( $html, $options ), $mode );
		}
	}
}
