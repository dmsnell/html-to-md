<?php

namespace WordPress\Experiments\HtmlToMarkdown;

class WP_Experimental_HTML_Renderer {
	/**
	 * Input HTML document which will be rendered.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var string
	 */
	private $html;

	/**
	 * Buffer holding the partial output while rendering, or
	 * the complete output once done rendering.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var string
	 */
	private $output = '';

	/**
	 * Configured options for this rendering.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var WP_Experimental_HTML_Renderer_Options
	 */
	private $options;

	/**
	 * Builds a line buffer while compiling block.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var WP_Experimental_HTML_Renderer_Line_Buffer
	 */
	private $line_buffer;

	/**
	 * Maintains track of the number of open elements in the stack
	 * of each given type.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var Array<string,int> $depths
	 */
	private $depths = array(
		'PRE' => 0,
		'OL'  => 0,
		'UL'  => 0,
	);

	/**
	 * Tracks open block containers.
	 *
	 * @var Array<WP_Experimental_HTML_Renderer_Block>
	 */
	private $stack = array();

	/**
	 * Source scopes outlive individual output blocks. A null descriptor
	 * consumes its own closer without applying a format (e.g. A without href).
	 *
	 * @var array<array{string, ?WP_Experimental_HTML_Renderer_Format}>
	 */
	private array $active_formats = array();

	/** Number of source frames already considered for this buffer. */
	private int $applied_depth = 0;

	/** Keep one space per collapsed token until more inline content arrives. */
	private int $pending_spaces = 0;

	/**
	 * Elements that end a paragraph. Inside a PRE or heading these are
	 * the minimum required line breaks between successive text runs.
	 */
	private const BLOCK_BREAKS = array(
		'ADDRESS'    => 1,
		'ARTICLE'    => 1,
		'ASIDE'      => 1,
		'BLOCKQUOTE' => 1,
		'CENTER'     => 1,
		'DETAILS'    => 1,
		'DIALOG'     => 1,
		'DIV'        => 1,
		'FIGCAPTION' => 1,
		'FIGURE'     => 1,
		'FOOTER'     => 1,
		'FORM'       => 1,
		'H1'         => 1,
		'H2'         => 1,
		'H3'         => 1,
		'H4'         => 1,
		'H5'         => 1,
		'H6'         => 1,
		'HEADER'     => 1,
		'HGROUP'     => 1,
		'HR'         => 1,
		'LEGEND'     => 1,
		'LI'         => 1,
		'MAIN'       => 1,
		'NAV'        => 1,
		'OL'         => 1,
		'P'          => 2,
		'PLAINTEXT'  => 1,
		'PRE'        => 1,
		'SEARCH'     => 1,
		'SECTION'    => 1,
		'SUMMARY'    => 1,
		'TABLE'      => 1,
		'UL'         => 1,
		'XMP'        => 1,
	);

	/** Source depth of the PRE or heading which owns the current line. */
	private ?int $leaf_depth = null;

	/** Adjacent block boundaries require at most two newlines between text runs. */
	private int $pending_breaks = 0;

	public function __construct( string $html, ?WP_Experimental_HTML_Renderer_Options $options = new WP_Experimental_HTML_Renderer_Options() ) {
		$this->html        = $html;
		$this->options     = $options;
	}

	public function to_markdown() {
		$p            = \WP_HTML_Processor::create_fragment( $this->html );
		$this->output = '';
		$this->line_buffer    = new WP_Experimental_HTML_Renderer_Line_Buffer();
		$this->active_formats = array();
		$this->pending_spaces = 0;
		$this->applied_depth  = 0;
		$this->leaf_depth     = null;
		$this->pending_breaks = 0;
		$this->depths['PRE']  = 0;

		$node_finder = \apply_filters( 'html_to_markdown_starting_node_finder', null );
		if ( \is_callable( $node_finder ) ) {
			// If it failed to find something, show everything.
			if ( ! \call_user_func( $node_finder, $p ) ) {
				$p = \WP_HTML_Processor::create_fragment( $this->html );
			};
		}
		$main_depth = $p->get_current_depth();

		$base_url_confidence = isset( $this->options->base_url ) ? PHP_INT_MAX : 0;

		while ( $p->get_current_depth() >= $main_depth && $p->next_token() ) {
			$token_name = $p->get_token_name();
			$is_closer  = $p->is_tag_closer();

			if ( $this->skip_hidden_content( $p ) ) {
				continue;
			}

			if ( isset( self::BLOCK_BREAKS[ $token_name ] ) ) {
				/*
				 * The processor pops an element before reporting its closer,
				 * including a virtual one. Only leaving the owner ends its line.
				 *
				 *     <pre>a<pre>b</pre>c</pre>
				 *     <h2>A<div><h2>B</h2>C</div>D</h2>
				 */
				if ( null !== $this->leaf_depth && $p->get_current_depth() >= $this->leaf_depth ) {
					$this->handle_nested_block( $p, $token_name, $is_closer );
					continue;
				}
				$this->finish_text_block();
			}

			switch ( $token_name ) {
				case '#text':
					$this->accept_text( $p->get_modifiable_text() );
					break;

				case 'LINK':
					if ( $base_url_confidence < 2 && 'canonical' === $p->get_attribute( 'rel' ) ) {
						$this->options->base_url = $p->get_attribute( 'href' );
						if ( true === $this->options->base_url ) {
							$this->options->base_url = null;
						} else {
							$base_url_confidence = 2;
						}
					}
					break;

				case 'META':
					if ( $base_url_confidence < 1 && 'og:url' === $p->get_attribute( 'property' ) ) {
						$this->options->base_url = $p->get_attribute( 'content' );
						if ( true === $this->options->base_url ) {
							$this->options->base_url = null;
						} else {
							$base_url_confidence = 1;
						}
					}
					break;

				case 'BR':
					/*
					 * In PRE a BR is literal text, including at the start of a
					 * code span. Elsewhere a BR leaves unopened formats alone.
					 *
					 *     <h2><pre><br>x</pre></h2> → ## `⏎ x`
					 *     <h2><b><br></b>x</h2>     → ## ⏎ x
					 */
					if ( $this->depths['PRE'] > 0 ) {
						$this->accept_text( "\n" );
						break;
					}
					$this->emit_pending_breaks();
					$this->pending_spaces = 0;
					$this->line_buffer->append_text( "\n" );
					break;

				case 'A':
				case 'B':
				case 'CODE':
				case 'EM':
				case 'I':
				case 'Q':
				case 'S':
				case 'STRONG':
				case 'SUB':
				case 'SUP':
					if ( $is_closer ) {
						$this->close_format( $token_name );
						break;
					}

					if ( 'CODE' === $token_name && $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_Code ) {
						$this->innermost_block()->infer_language( $p );
					}

					if ( 'A' === $token_name ) {
						$href   = $p->get_attribute( 'href' );
						$format = \is_string( $href ) ? new WP_Experimental_HTML_Renderer_Format_Link( $href ) : null;
					} else {
						$format = WP_Experimental_HTML_Renderer_Format_Generic::from_html_tag( $token_name );
					}
					$this->active_formats[] = array( $token_name, $format );
					break;

				case 'BLOCKQUOTE':
					if ( $is_closer ) {
						$this->flush_block();
					} else {
						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_Blockquote() );
					}
					break;

				case 'PRE':
				case 'H1':
				case 'H2':
				case 'H3':
				case 'H4':
				case 'H5':
				case 'H6':
					if ( $is_closer ) {
						break;
					}

					$this->leaf_depth = $p->get_current_depth();
					if ( 'PRE' === $token_name ) {
						$this->depths['PRE'] = 1;
						$block               = new WP_Experimental_HTML_Renderer_Block_Code();
						$block->infer_language( $p );
					} else {
						$block = new WP_Experimental_HTML_Renderer_Block_ATX( (int) $token_name[1] );
					}
					$block->append_line( $this->line_buffer );
					$this->enter_block( $block );
					unset( $block );
					break;

				case 'HR':
					// HR is void. Attach it to its parent immediately.
					$this->enter_block( new WP_Experimental_HTML_Renderer_Block_Thematic_Break() );
					$this->flush_block();
					break;

				case 'IMG':
					$src = $p->get_attribute( 'src' );
					if ( ! \is_string( $src ) || empty( \trim( $src ) ) ) {
						// Only consider images which contain some content.
						break;
					}

					$alt = $p->get_attribute( 'alt' );
					$alt = \is_string( $alt ) ? $alt : '';

					/*
					 * An image inside PRE contributes literal text. Include
					 * any backticks in the description when choosing delimiters.
					 *
					 *     <h2><pre><img src=x alt="a`b"></pre></h2> → ## ``⌊a`b⌉``
					 */
					if ( $this->depths['PRE'] > 0 ) {
						if ( '' !== $alt ) {
							$this->accept_text( "⌊{$alt}⌉" );
						}
						break;
					}

					$title = $p->get_attribute( 'title' );
					$title = \is_string( $title ) ? $title : '';

					$this->prepare_content();
					$this->line_buffer->require_format( new WP_Experimental_HTML_Renderer_Format_Image( $src, $alt, $title ) );
					$this->line_buffer->release_format();
					$this->ensure_paragraph();
					break;

				case 'LI':
					if ( $is_closer || $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_List ) {
						break;
					}

					/*
					 * Treat a stray LI inside a table as a paragraph. No UL or OL
					 * closer would pop a synthetic list before the cell ends.
					 *
					 *     <tr><td><li>item</li></td><td>value</td></tr>
					 *     <td><blockquote><li>quoted</li></blockquote></td>
					 */
					if ( ! \in_array( 'TABLE', $p->get_breadcrumbs(), true ) ) {
						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_List( '' ) );
					}
					break;

				case 'OL':
				case 'UL':
					if ( $is_closer ) {
						$this->flush_block();
					} else {
						$type  = $p->get_attribute( 'type' );

						if ( 'UL' === $token_name ) {
							$type = \is_string( $type ) ? \strtolower( \trim( $type, " \t\f\r\n" ) ) : '';
							$bullets_syntax = array(
								'circle'   => '*',
								'disc'     => '-',
							);
							$bullets_presentational = array(
								'circle'   => '•',
								'disc'     => '◦',
								'square'   => '▪',
								'triangle' => '‣',
								'dash'     => '⁃',
							);
							$bullets = 'syntax' === $this->options->display_mode
								? $bullets_syntax
								: $bullets_presentational;
							$style = $bullets_presentational[ $type ] ?? null;
							$style = $style ?? \array_values( $bullets )[ $this->depths['UL'] % \count( $bullets ) ];
						} elseif ( 'OL' === $token_name ) {
							$style = \in_array( $type, [ '1', 'a', 'A', 'i', 'I' ], true )
								? $type
								: [ '1', 'a', 'A', 'i', 'I' ][ $this->depths['OL'] % 5 ];

							$start = $p->get_attribute( 'start' );
							if (
								\is_string( $start ) &&
								\strspn( $start, '0123456789' ) === \strlen( $start )
							) {
								$start = (int) $start;
							} else {
								$start = 1;
							}

							// @todo this would be better communicated structurally.
							$style = "{$style}.{$start}";
						}

						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_List( $style ) );
					}
					$this->depths[ $token_name ] += $is_closer ? -1 : 1;
					break;

				case 'TABLE':
					if ( $is_closer ) {
						$this->flush_block();
					} else {
						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_Table( $this->options ) );
					}
					break;

				case 'TR':
				case 'TD':
				case 'TH':
					$this->handle_table_boundary( $p, $token_name, $is_closer );
					break;
			}
		}

		// Handle parsing failures.
		if ( $p->paused_at_incomplete_token() || null !== $p->get_last_error() ) {
			switch ( $this->options->recovery_mode ) {
				// @todo: Add default 'reduced-fidelity' mode continuing with Tag Processor.

				case 'abort':
				default:
					/*
					 * @todo Returning `null` would be a clearer signature, but also requiring
					 *       typing the function as `?string`, and that calling code check the
					 *       output for nullity. This could be resolved with different public
					 *       interfaces that wrap the conditional response, for example, with
					 *       `wp_html_to_markdown()` and `wp_try_html_to_markdown()`, but with
					 *       better names.
					 */
					return '';
			}
		}

		$this->finish_formats();
		while ( \count( $this->stack ) > 0 ) {
			$this->flush_block();
		}

		return $this->output;
	}

	private function flush_block() {
		$block = $this->close_innermost_block();
		if ( null === $block || $block->is_empty() ) {
			return;
		}

		$parent = $this->innermost_block();
		if ( $parent instanceof WP_Experimental_HTML_Renderer_Block ) {
			$parent->append( $block );
		} else {
			if ( '' !== $this->output ) {
				$this->output .= "\n" === $this->output[ \strlen( $this->output ) - 1 ] ? "\n" : "\n\n";
			}
			$this->output .= \ltrim( $block->flush( $this->options ), "\n" );
		}
	}

	/**
	 * A cell ends even when it contains no text block to flush.
	 * The HTML processor supplies any omitted closing tags.
	 *
	 *     <tr><td><td>49</tr> → |  | 49 |
	 */
	private function handle_table_boundary( \WP_HTML_Processor $p, string $tag, bool $is_closer ): void {
		// Inside a PRE or heading the separators remain literal text.
		if ( null !== $this->leaf_depth ) {
			$this->finish_formats();
			if ( 'TR' === $tag ) {
				$this->emit_pending_breaks();
				$this->line_buffer->append_text( $is_closer ? "\n" : '| ' );
			} elseif ( $is_closer ) {
				$this->line_buffer->append_text( ' | ' );
			}
			return;
		}

		$this->finish_text_block();
		$table = $this->innermost_block();
		if ( ! ( $table instanceof WP_Experimental_HTML_Renderer_Block_Table ) ) {
			return;
		}

		if ( 'TR' === $tag ) {
			if ( $is_closer ) {
				$table->end_row();
			}
		} elseif ( $is_closer ) {
			$table->end_cell();
		} else {
			$is_header = 'TH' === $tag || $p->matches_breadcrumbs( array( 'THEAD', 'TR', 'TD' ) );
			$table->start_cell( $is_header );
		}
	}

	/**
	 * PRE and headings own one line buffer until their source element closes.
	 * Defer descendant boundaries until content arrives. Adjacent boundaries
	 * combine, but an explicit newline or BR separates them.
	 *
	 *     <pre>a<div></div>b</pre>         → a\nb
	 *     <pre>a<div><p>b</p></div>c</pre> → a\n\nb\n\nc
	 *     <pre>a<div><br></div>b</pre>     → a\n\n\nb
	 */
	private function handle_nested_block( \WP_HTML_Processor $p, string $tag, bool $is_closer ): void {
		$this->pending_spaces = 0;
		$this->pending_breaks = \max( $this->pending_breaks, self::BLOCK_BREAKS[ $tag ] );
		if ( 'HR' === $tag ) {
			$break = new WP_Experimental_HTML_Renderer_Block_Thematic_Break();
			$this->accept_text( $break->flush( $this->options ) );
			$this->pending_breaks = 1;
			return;
		}

		if ( 'PRE' !== $tag ) {
			return;
		}

		/*
		 * A nested PRE can provide a language hint. In a heading only
		 * the outermost PRE requests inline code.
		 *
		 *     <pre><pre class="language-php">echo 1;</pre></pre>
		 *     <h2>Before<pre>x<pre>y</pre></pre>After</h2> → ## Before⏎ `x⏎ y`⏎ After
		 */
		$this->depths['PRE'] += $is_closer ? -1 : 1;
		$block = $this->innermost_block();
		if ( $block instanceof WP_Experimental_HTML_Renderer_Block_Code ) {
			if ( ! $is_closer ) {
				$block->infer_language( $p );
			}
		} elseif ( 0 === $this->depths['PRE'] ) {
			$this->close_format( 'PRE' );
		} elseif ( ! $is_closer && 1 === $this->depths['PRE'] ) {
			$this->active_formats[] = array( 'PRE', WP_Experimental_HTML_Renderer_Format_Generic::from_html_tag( 'CODE' ) );
		}
	}

	private function emit_pending_breaks(): void {
		if ( 0 === $this->pending_breaks ) {
			return;
		}

		/*
		 * Preserved whitespace and images can each precede a boundary.
		 * Only images contribute content without adding bytes to the buffer.
		 *
		 *     <pre> <div>x</div></pre>                → " \nx"
		 *     <h2><img src=x alt=A><div>B</div></h2> → ## ⌊A⌉⏎ B
		 */
		if ( '' !== $this->line_buffer->raw_buffer() || $this->line_buffer->has_non_whitespace_content() ) {
			$this->line_buffer->append_text( \str_repeat( "\n", $this->pending_breaks ) );
		}
		$this->pending_breaks = 0;
		$this->pending_spaces = 0;
	}

	/**
	 * Outside PRE, defer leading whitespace until content arrives. The processor
	 * may split it into a token of its own, including decoded character references.
	 */
	private function accept_text( string $chunk ): void {
		if ( '' === $chunk ) {
			return;
		}

		$preformatted = $this->depths['PRE'] > 0;
		if ( ! $preformatted ) {
			$chunk = \preg_replace( '~[ \t\f\r\n]+~', ' ', $chunk );
			if ( ' ' === $chunk[0] ) {
				++$this->pending_spaces;
				$chunk = \substr( $chunk, 1 );
				if ( '' === $chunk ) {
					return;
				}
			}
		}

		$this->prepare_content();
		if ( ! $preformatted && ' ' === $chunk[-1] ) {
			++$this->pending_spaces;
			$chunk = \substr( $chunk, 0, -1 );
		}

		$this->line_buffer->append_text( $chunk );
		$this->ensure_paragraph();
	}

	private function ensure_paragraph(): void {
		if (
			null === $this->leaf_depth &&
			! ( $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_Paragraph ) &&
			$this->line_buffer->has_non_whitespace_content()
		) {
			$paragraph = new WP_Experimental_HTML_Renderer_Block_Paragraph();
			$paragraph->append_line( $this->line_buffer );
			$this->enter_block( $paragraph );
		}
	}

	/** Spaces belong inside continuing spans, but outside newly opened ones. */
	private function prepare_content(): void {
		$this->emit_pending_breaks();
		if ( $this->pending_spaces > 0 ) {
			// Moving several leading spaces outside a link can produce indented code.
			// Preserve per-token spaces between words, and one at the block edge.
			$count = $this->line_buffer->has_non_whitespace_content() ? $this->pending_spaces : 1;
			$this->line_buffer->append_text( \str_repeat( ' ', $count ) );
			$this->pending_spaces = 0;
		}

		// Only PRE inside a heading needs inline syntax for its literal text.
		if ( 0 === $this->depths['PRE'] || $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_ATX ) {
			$this->activate_formats();
		}
	}

	private function activate_formats(): void {
		while ( $this->applied_depth < \count( $this->active_formats ) ) {
			$format = $this->active_formats[ $this->applied_depth++ ][1];
			if ( null !== $format ) {
				$this->line_buffer->require_format( $format );
			}
		}
	}

	private function close_format( string $tag ): void {
		$last = \count( $this->active_formats ) - 1;
		if ( $last < 0 || $this->active_formats[ $last ][0] !== $tag ) {
			return;
		}

		$this->release_to_depth( $last );
		\array_pop( $this->active_formats );
	}

	private function release_to_depth( int $depth ): void {
		while ( $this->applied_depth > $depth ) {
			if ( null !== $this->active_formats[ --$this->applied_depth ][1] ) {
				$this->line_buffer->release_format();
			}
		}
	}

	/** End the Markdown spans, retaining HTML context for the next block. */
	private function finish_formats(): void {
		$this->pending_spaces = 0;
		$this->release_to_depth( 0 );
	}

	/**
	 * Finish the paragraph, PRE or heading that owns the line. Leave its
	 * container open for the next block and discard any trailing boundary.
	 *
	 *     <blockquote>Before<pre>x</pre>After</blockquote>
	 */
	private function finish_text_block(): void {
		$this->finish_formats();
		$this->ensure_paragraph();
		if ( null !== $this->leaf_depth || $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_Paragraph ) {
			$this->flush_block();
		}

		$this->pending_breaks = 0;
		$this->leaf_depth     = null;
		$this->depths['PRE']  = 0;
		$this->line_buffer    = new WP_Experimental_HTML_Renderer_Line_Buffer();
	}

	private function skip_hidden_content( $p ) {
		$token_name = $p->get_token_name();
		switch ( $token_name ) {
			case 'BUTTON':
			case 'DATALIST':
			case 'IFRAME':
			case 'INPUT':
			case 'OPTION':
			case 'PARAM':
			case 'SELECT':
			case 'SVG':
			case 'TEMPLATE':
			case 'TEXTAREA':
			case 'TITLE':
				goto skip;
		}

		$hidden = $p->get_attribute( 'hidden' );
		if (
			isset( $hidden ) &&
			!( \is_string( $hidden ) && 0 === \strcasecmp( $hidden, 'until-found' ) )
		) {
			goto skip;
		}

		$hidden = $p->get_attribute( 'aria-hidden' );
		if ( \is_string( $hidden ) && 0 === \strcasecmp( $hidden, 'true' ) ) {
			goto skip;
		}

		return false;

		skip:
		if ( !$p->expects_closer() ) {
			return true;
		}

		$depth = $p->get_current_depth();
		while ( $p->next_token() && $depth <= $p->get_current_depth() ) {
			continue;
		}
		return true;
	}

	private function enter_block( WP_Experimental_HTML_Renderer_Block $block ) {
		$this->stack[] = $block;
	}

	private function close_innermost_block(): ?WP_Experimental_HTML_Renderer_Block {
		return \array_pop( $this->stack );
	}

	private function innermost_block(): ?WP_Experimental_HTML_Renderer_Block {
		$stack_size = \count( $this->stack );

		return $stack_size > 0 ? $this->stack[ $stack_size - 1 ] : null;
	}
}
