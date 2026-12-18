<?php

namespace WordPress\Experiments\HtmlToMarkdown;

/**
 * A TD or TH reserves a column even if no paragraph ever arrives.
 * Keep completed rows as Markdown. A parser discards cells beyond
 * the header width, so wait for the widest row before sizing it.
 *
 *     <tr><th>Plan<th>Fee</tr> → | Plan | Fee |
 *                                | ---  | --- |
 *     <tr><td><td>49</tr>      → |      | 49 |
 */
class WP_Experimental_HTML_Renderer_Block_Table extends WP_Experimental_HTML_Renderer_Block {
	private const MAX_PADDING = 32;

	private string $caption = '';
	private string $header  = '|';
	private string $body    = '';
	private string $after   = '';

	/** Maximum display width of the serialized Markdown in each column. */
	private array $column_widths = array();
	private int $header_columns  = 0;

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

			/*
			 * Replace each line break with one space. The next space or
			 * break may be significant inside an inline code span.
			 *
			 *     <td><code>a<br>  b</code></td> → | `a  b` |
			 *     <td><code>a<br><br>b</code></td> → | `a  b` |
			 */
			$this->cell .= \preg_replace( '/\r\n|[\r\n]/', ' ', $text );
		}
	}

	public function end_cell(): void {
		// Table parsing precedes inline parsing, even inside a code span.
		$cell   = \str_replace( '|', '\|', $this->cell );
		$column = $this->columns - 1;

		// Include the three dashes in the delimiter row.
		$this->column_widths[ $column ] = \max( $this->column_widths[ $column ] ?? 3, \mb_strwidth( $cell ) );

		$this->row .= ' ' . $cell . ' |';
		$this->cell = '';
	}

	public function end_row(): void {
		if ( 0 === $this->columns ) {
			return;
		}

		if ( $this->header_row && 0 === $this->header_columns && '' === $this->body ) {
			$this->header         = $this->row;
			$this->header_columns = $this->columns;
		} else {
			$this->body .= $this->row . "\n";
		}

		$this->row        = '|';
		$this->columns    = 0;
		$this->header_row = true;
	}

	public function is_empty(): bool {
		return empty( $this->column_widths ) && '' === $this->caption;
	}

	/**
	 * Align only interior pipes. Literal pipes were escaped in end_cell(),
	 * so even a code span containing " | " cannot introduce a separator.
	 *
	 *     <td><code>a | b</code></td><td>c</td> → | `a \| b` | c |
	 *
	 * One long URL could otherwise add thousands of spaces to every row.
	 * Once a gap is too wide, leave the rest of this row compact.
	 *
	 * The byte offsets span one row up to, but excluding, its newline.
	 * Passing the bounds avoids copying a potentially very large row.
	 */
	private function align_row( string $rows, int $start = 0, ?int $end = null ): string {
		$end     ??= \strlen( $rows );
		$aligned   = '| ';
		$start    += \strlen( '| ' );
		$closing   = $end - \strlen( ' |' );
		$column    = 0;

		while ( false !== ( $separator = \strpos( $rows, ' |', $start ) ) && $separator < $closing ) {
			$cell    = \substr( $rows, $start, $separator - $start );
			$padding = $this->column_widths[ $column ] - \mb_strwidth( $cell );
			if ( $padding > self::MAX_PADDING ) {
				break;
			}

			$aligned .= $cell;
			$aligned .= \str_repeat( ' ', $padding ) . ' | ';
			$start    = $separator + \strlen( ' | ' );
			++$column;
		}

		$aligned .= \substr( $rows, $start, $end - $start );
		return $aligned;
	}

	public function flush( WP_Experimental_HTML_Renderer_Options $options ): string {
		$columns = \count( $this->column_widths );
		if ( 0 === $columns ) {
			return \rtrim( $this->caption );
		}

		/*
		 * Preserve a first data row by synthesizing a blank header.
		 * Pad a short header so later cells are never truncated.
		 *
		 *     <tr><th>A</tr><tr><td>1<td>2</tr> → | A   |  |
		 *                                          | --- | --- |
		 *                                          | 1   | 2 |
		 */
		$header = $this->header . \str_repeat( '  |', $columns - $this->header_columns );
		$rule   = '|' . \str_repeat( ' --- |', $columns );
		$table  = $this->caption . $this->align_row( $header ) . "\n" . $this->align_row( $rule );

		// The final widths are known. Read one newline-terminated row at a time.
		$start = 0;
		while ( false !== ( $end = \strpos( $this->body, "\n", $start ) ) ) {
			$table .= "\n";
			$table .= $this->align_row( $this->body, $start, $end );
			$start  = $end + 1;
		}
		$table .= $this->after;
		return $table;
	}
}
