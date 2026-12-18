<?php

namespace WordPress\Experiments\HtmlToMarkdown;

class WP_Experimental_HTML_Renderer_Block_Paragraph extends WP_Experimental_HTML_Renderer_Block {
	/**
	 * @var Array<WP_Experimental_HTML_Renderer_Line_Buffer>
	 */
	public array $lines = array();

	public function append_line( WP_Experimental_HTML_Renderer_Line_Buffer $line ): void {
		$this->lines[] = $line;
	}

	public function flush( WP_Experimental_HTML_Renderer_Options $options ): string {
		$md = array();
		foreach ( $this->lines as $line ) {
			if ( ! $line->has_non_whitespace_content() ) {
				continue;
			}

			// Keep the image and any enclosing link intact, even beyond the soft limit.
			$text = $line->is_sole_image()
				? $line->flush_sole_image( $options )
				: $line->flush( $options, allow_wrapping: true );
			$md[] = \rtrim( $text, " \t\f\r\n" );
		}

		return \implode( "\n\n", $md );
	}

	public function is_empty(): bool {
		foreach ( $this->lines as $line ) {
			if ( ! $line->is_empty() ) {
				return false;
			}
		}

		return true;
	}
}
