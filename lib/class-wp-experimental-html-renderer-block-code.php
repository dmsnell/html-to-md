<?php

namespace WordPress\Experiments\HtmlToMarkdown;

class WP_Experimental_HTML_Renderer_Block_Code extends WP_Experimental_HTML_Renderer_Block {
	public ?WP_Experimental_HTML_Renderer_Line_Buffer $code = null;

	public ?string $language = null;

	public ?string $language_fallback = null;

	public function append_line( WP_Experimental_HTML_Renderer_Line_Buffer $line ): void {
		$this->code = $line;
	}

	public function infer_language( \WP_HTML_Processor $processor ): void {
		if ( isset( $this->language ) ) {
			return;
		}

		$language_map = array(
			'c++'     => 'cpp',
			'eix'     => 'elixir',
			'erl'     => 'erlang',
			'golang'  => 'go',
			'md'      => 'markdown',
			'js'      => 'javascript',
			'patch'   => 'diff',
			'py'      => 'python',
			'python2' => 'python',
			'python3' => 'python',
			'rs'      => 'rust',
			'ts'      => 'typescript',
		);

		$known_languages = array( 'asm', 'apl', 'bash', 'c', 'cpp', 'clojure', 'clojurescript', 'commonlisp', 'diff', 'elixir', 'erlang', 'go', 'html', 'javascript', 'lisp', 'php', 'python', 'rust', 'scheme', 'typescript' );
		$known_rejects   = array( 'nil', 'src' );
		$try_slug = function ( $trial ) use ( $language_map, $known_languages, $known_rejects ) {
			if ( \in_array( $trial, $known_rejects, true ) || \in_array( $this->language, $known_languages, true ) ) {
				return;
			}

			$trial = $language_map[ $trial ] ?? $trial;
			if ( \in_array( $trial, $known_languages, true ) ) {
				$this->language = $trial;
				return;
			}

			$this->language_fallback = $trial;
		};

		switch ( $processor->get_token_name() ) {
			case 'PRE':
			case 'CODE':
				$class_list = $processor->class_list();
				if ( ! isset( $class_list ) ) {
					break;
				}

				foreach ( $processor->class_list() as $class ) {
					if ( \str_starts_with( $class, 'language-' ) ) {
						$try_slug( \substr( $class, 9 ) );
					}

					if ( \str_starts_with( $class, 'pre-' ) || \str_starts_with( $class, 'src-' ) ) {
						$try_slug( \substr( $class, 4 ) );
						return;
					}

					$try_slug( $class );
				}
				break;
		}
	}

	public function flush( WP_Experimental_HTML_Renderer_Options $options ): string {
		if ( ! isset( $this->code ) || $this->code->is_empty() ) {
			return '';
		}

		$indent       = \implode( '', $options->indent );
		$slug         = $this->language ?? $this->language_fallback ?? '';
		$fence_length = 3;
		$buffer       = '';

		/*
		 * Prevent a backtick in the language slug from invalidating the fence opening.
		 *
		 * Example:
		 *
		 *     <pre class="language-```">...</pre>
		 */
		if ( \str_contains( $slug, '`' ) ) {
			$slug = '';
		}

		// Character references can introduce carriage returns after HTML newline normalization.
		$code = \str_replace( array( "\r\n", "\r" ), "\n", $this->code->raw_buffer() );
		foreach ( \explode( "\n", $code ) as $line ) {
			/*
			 * Keep both fences longer than any run of backticks that could
			 * close the block. A closing fence allows up to three columns of
			 * indentation and only spaces or tabs after the backticks.
			 *
			 *     <pre>first<br>   ```<br>last</pre>   3 spaces → enclose with ````
			 *     <pre>first<br>    ```<br>last</pre>  4 spaces → enclose with ```
			 *
			 * Tab stops are four columns apart. A tab spans four columns
			 * at the start of a line, two after a "> " quote prefix, and
			 * one after a three-space list prefix.
			 *
			 * Containers add their prefixes later, so count each tab as one
			 * column here. At worst this makes the fences longer than needed.
			 */
			$start = \strspn( $line, " \t", 0, 3 );
			$ticks = \strspn( $line, '`', $start );
			$end   = $start + $ticks;
			if ( $ticks >= $fence_length && \strspn( $line, " \t", $end ) === \strlen( $line ) - $end ) {
				$fence_length = $ticks + 1;
			}

			$chunk             = "{$indent}{$line}\n";
			$is_all_whitespace = \strspn( $chunk, " \t\f\r\n" ) === \strlen( $chunk );
			$buffer           .= $is_all_whitespace ? "\n" : $chunk;
		}
		$buffer = \trim( $buffer, "\n" );
		$fence  = \str_repeat( '`', $fence_length );
		return "{$indent}{$fence}{$slug}\n{$buffer}\n{$indent}{$fence}\n";
	}

	public function is_empty(): bool {
		return null === $this->code || $this->code->is_empty();
	}
}
