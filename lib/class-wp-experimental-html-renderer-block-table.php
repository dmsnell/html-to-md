<?php

namespace WordPress\Experiments\HtmlToMarkdown;

/**
 * A TD or TH reserves a column even if no paragraph ever arrives.
 * Keep completed rows as Markdown. A parser discards cells beyond
 * the header width, so wait for the widest row before sizing it.
 *
 *     <tr><th>Plan<th>Fee</tr> → | Plan | Fee |
 *                                | --- | --- |
 *     <tr><td><td>49</tr>      → |  | 49 |
 */
class WP_Experimental_HTML_Renderer_Block_Table extends WP_Experimental_HTML_Renderer_Block {
	private string $caption = '';
	private string $header  = '|';
	private string $body    = '';
	private string $after   = '';

	private int $width          = 0;
	private int $header_columns = 0;

	private string $row      = '|';
	private string $cell     = '';
	private int $columns     = 0;
	private bool $header_row = true;

	public function __construct( private WP_Experimental_HTML_Renderer_Options $options ) {}

	public function start_cell( bool $is_header ): void {
		++$this->columns;
		$this->header_row = $this->header_row && $is_header;
	}

	public function append( WP_Experimental_HTML_Renderer_Block $block ): void {
		if ( 0 === $this->columns ) {
			$this->caption .= \trim( $block->flush( $this->options ) ) . "\n\n";
			return;
		}

		/*
		 * A cell occupies a single physical line. Keep blocks that
		 * require their own lines intact after the table, including
		 * code nested in a quote or list.
		 *
		 *     <td><blockquote><pre>first<br>second</pre></blockquote></td>
		 */
		if ( ! ( $block instanceof WP_Experimental_HTML_Renderer_Block_Paragraph ) ) {
			$this->after .= "\n\n" . \trim( $block->flush( $this->options ), "\n" );
			return;
		}

		foreach ( $block->lines as $line ) {
			$text = \trim( $line->flush( $this->options, allow_wrapping: false ) );
			if ( '' === $text ) {
				continue;
			}

			if ( '' !== $this->cell ) {
				$this->cell .= ' ';
			}
			$this->cell .= \preg_replace( '/[\r\n][\r\n \t]*/', ' ', $text );
		}
	}

	public function end_cell(): void {
		// Table parsing precedes inline parsing, even inside a code span.
		$this->row .= ' ' . \str_replace( '|', '\|', $this->cell ) . ' |';
		$this->cell = '';
	}

	public function end_row(): void {
		if ( 0 === $this->columns ) {
			return;
		}

		if ( 0 === $this->width && $this->header_row ) {
			$this->header         = $this->row;
			$this->header_columns = $this->columns;
		} else {
			$this->body .= "\n" . $this->row;
		}

		$this->width      = \max( $this->width, $this->columns );
		$this->row        = '|';
		$this->columns    = 0;
		$this->header_row = true;
	}

	public function is_empty(): bool {
		return 0 === $this->width && '' === $this->caption;
	}

	public function flush( WP_Experimental_HTML_Renderer_Options $options ): string {
		if ( 0 === $this->width ) {
			return \rtrim( $this->caption );
		}

		/*
		 * Preserve a first data row by synthesizing a blank header.
		 * Pad a short header so later cells are never truncated.
		 *
		 *     <tr><th>A</tr><tr><td>1<td>2</tr> → | A |  |
		 *                                          | --- | --- |
		 *                                          | 1 | 2 |
		 */
		$header = $this->header . \str_repeat( '  |', $this->width - $this->header_columns );
		$rule   = '|' . \str_repeat( ' --- |', $this->width );
		return $this->caption . $header . "\n" . $rule . $this->body . $this->after;
	}
}
