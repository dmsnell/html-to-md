<?php

namespace WordPress\Experiments\HtmlToMarkdown;

class WP_Experimental_HTML_Renderer_Block_Thematic_Break extends WP_Experimental_HTML_Renderer_Block {
	public function flush( WP_Experimental_HTML_Renderer_Options $options ): string {
		return '---';
	}

	public function is_empty(): bool {
		return false;
	}
}
