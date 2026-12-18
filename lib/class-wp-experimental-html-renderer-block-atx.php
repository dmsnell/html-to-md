<?php

namespace WordPress\Experiments\HtmlToMarkdown;

class WP_Experimental_HTML_Renderer_Block_ATX extends WP_Experimental_HTML_Renderer_Block {
	public int                                        $level   = 1;
	public ?WP_Experimental_HTML_Renderer_Line_Buffer $heading = null;

	public function __construct( int $level ) {
		$this->level = $level;
	}

	public function append_line( WP_Experimental_HTML_Renderer_Line_Buffer $line ): void {
		$this->heading = $line;
	}

	public function flush( WP_Experimental_HTML_Renderer_Options $options ): string {
		if ( $this->is_empty() ) {
			return '';
		}

		$prefix = \str_repeat( '#', \max( 1, \min( 6, $this->level ) ) );
		// A physical newline would end the heading. Retain each break visually.
		$heading = \strtr( $this->heading->flush( $options, allow_wrapping: false ), array( "\n" => "⏎ " ) );

		return "\n{$prefix} " . \rtrim( $heading, ' ' ) . "\n";
	}

	public function is_empty(): bool {
		return null === $this->heading || (
			$this->heading->is_empty() && ! \str_contains( $this->heading->raw_buffer(), "\n" )
		);
	}
}
