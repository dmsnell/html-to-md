<?php

namespace WordPress\Experiments\HtmlToMarkdown;

/**
 * Stores formatting information while building a line for rendering.
 */
class WP_Experimental_HTML_Renderer_Line_Buffer {
	/**
	 * Contains the plaintext content of the buffer, without any syntax.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Byte offsets into buffer where the format for the given format index
	 * starts to apply or ends: nonnegative for opens, bitwise complement for closes.
	 * This distinguishes opening and closing at byte zero (e.g. an image).
	 *
	 * Example:
	 *
	 *     $buffer         = 'The dog did it!';
	 *     $format_offsets = array( 4, -8 );
	 *     $format_indices = array( 0, 0 );
	 *     $formats        = array( new InlineFormat_Generic( 'emphasizing' ) );
	 *
	 * @see self::$formats
	 *
	 * @var Array<int>
	 */
	private array $format_offsets = array();

	/**
	 * Format index for each opening or closing event in {@see self::$format_offsets}.
	 *
	 * @see self::$formats
	 *
	 * @var Array<int>
	 */
	private array $format_indices = array();

	/**
	 * Stack of indices into {@see self::$formats} for formats still open.
	 *
	 * @var int[]
	 */
	private array $open_formats = array();

	/** Index of the outermost active span for each non-quoting effect. */
	private array $active_effects = array();

	/** Format index of the image while it remains the line's only content. */
	private ?int $sole_image_index = null;

	/**
	 * Number of registered formats when inline content last arrived.
	 *
	 * The monotonically increasing format index also tells us whether
	 * content arrived after a format opened. At closing, an index below
	 * this count means the format enclosed content.
	 *
	 * For <strong>Hello<em></em></strong> the comparison works as follows.
	 *
	 *     Event          Index   Count   Index < Count
	 *     Open STRONG      0       0
	 *     Append "Hello"   -       1
	 *     Open EM          1       1
	 *     Close EM         1       1     1 < 1  false
	 *     Close STRONG     0       1     0 < 1  true
	 */
	private int $format_count_at_last_content = 0;

	/**
	 * A nonbreaking space can label a link, but cannot flank an emphasis
	 * delimiter. Keep its arrival separate until the enclosing formats close.
	 *
	 *     A<strong>&nbsp;</strong>B → A\u{00A0}B
	 *     <a href="https://example.org">&nbsp;</a> → [\u{00A0}](https://example.org)
	 */
	private int $format_count_at_last_nbsp = 0;

	/**
	 * Spans without inline text, keyed by format index. True means the span
	 * is empty. False means it enclosed an empty-alt image whose syntax
	 * depends on whether more content arrives before the line ends.
	 *
	 *     <a href="https://example.org"><img src=x alt=""></a>  → [![](x)](https://example.org)
	 *     <a href="https://example.org"><img src=x alt=""></a>B → B
	 *
	 * @var array<int, bool>
	 */
	private array $empty_inline_spans = array();

	private bool $has_content = false;

	/**
	 * Inline formats in registration order.
	 *
	 * @see self::$format_offsets
	 * @see self::$format_indices
	 *
	 * @var array<WP_Experimental_HTML_Renderer_Format>
	 */
	private array $formats = array();

	public function append_text( string $text ) {
		$this->buffer .= $text;
		$start         = \strspn( $text, " \t\f\r\n" );
		if ( $start === \strlen( $text ) ) {
			return;
		}

		$this->has_content      = true;
		$this->sole_image_index = null;

		/*
		 * NBSP starts with 0xC2 in UTF-8. Only check the entire chunk for
		 * whitespace when its first non-ASCII-space byte could start NBSP.
		 *
		 *     <em>&nbsp;&nbsp;</em> → two spaces without emphasis
		 *     <em>©</em>             → _©_ (same first byte)
		 */
		if ( "\xc2" === $text[ $start ] && \preg_match( '/\A[ \t\f\r\n\x{a0}]+\z/u', $text ) ) {
			$this->format_count_at_last_nbsp = \count( $this->formats );
		} else {
			$this->format_count_at_last_content = \count( $this->formats );
		}
	}

	public function require_format( WP_Experimental_HTML_Renderer_Format $format ) {
		$next_format_at = \count( $this->formats );

		if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Image ) {
			$this->sole_image_index = $this->has_content ? null : $next_format_at;
			$this->has_content      = true;

			// Alternative text contributes content to enclosing formats.
			if ( '' !== $format->alt_text ) {
				$this->format_count_at_last_content = $next_format_at;
			}
		}

		$this->formats[]      = $format;
		$this->open_formats[] = $next_format_at;

		/*
		 * Keep the matching stack entry for a repeated style, but record
		 * only its outer boundaries. An inner tag emits no delimiter and
		 * must not separate adjacent spans of another style.
		 *
		 *     <b>a<strong>b</strong>c</b> → **abc**
		 *     <em><b>a</b><i><b>b</b></i></em> → _**ab**_
		 *
		 * Each level of quotation still contributes its own marks.
		 *
		 *     <q>a<q>b</q>c</q> → “a‘b’c”
		 */
		if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Generic && 'quoting' !== $format->type ) {
			if ( isset( $this->active_effects[ $format->type ] ) ) {
				return;
			}
			$this->active_effects[ $format->type ] = $next_format_at;
		}

		$this->format_offsets[] = \strlen( $this->buffer );
		$this->format_indices[] = $next_format_at;
	}

	public function release_format() {
		// assert( ! empty( $this->open_formats ) );
		if ( empty( $this->open_formats ) ) {
			return;
		}

		$index  = \array_pop( $this->open_formats );
		$format = $this->formats[ $index ];
		if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Generic && 'quoting' !== $format->type ) {
			if ( $index !== $this->active_effects[ $format->type ] ) {
				return;
			}
			/*
			 * A list may retain thousands of completed line buffers. Release
			 * the hash table itself when the last effect ends.
			 *
			 *     <ul><li><b>a</b></li><li><b>b</b></li>…</ul>
			 */
			if ( 1 === \count( $this->active_effects ) ) {
				$this->active_effects = array();
			} else {
				unset( $this->active_effects[ $format->type ] );
			}
		}

		$has_inline_content = $index < $this->format_count_at_last_content || (
			$index < $this->format_count_at_last_nbsp &&
			! \in_array( $format->type ?? null, array( 'bolding', 'emphasizing', 'striking-out' ), true )
		);
		$is_image = $format instanceof WP_Experimental_HTML_Renderer_Format_Image;

		if ( ! $has_inline_content && ! $is_image ) {
			$this->empty_inline_spans[ $index ] = null === $this->sole_image_index || $index > $this->sole_image_index;
		}

		$this->format_offsets[] = ~\strlen( $this->buffer );
		$this->format_indices[] = $index;
	}

	public function raw_buffer(): string {
		return $this->buffer;
	}

	/** Keep a standalone image and its enclosing formats on one paragraph line. */
	public function flush_sole_image( WP_Experimental_HTML_Renderer_Options $options ): string {
		$events = $this->image_events( $options );
		return self::join( WP_Experimental_HTML_Renderer_Group::runs( $events, $options->display_mode ) );
	}

	/**
	 * Only whitespace can accompany a sole image. Discard it before a link
	 * absorbs it into its label. The image description arrives as a literal.
	 *
	 *     <a href="https://example.org"><img src=x alt=A><br><br></a>
	 *     → [![A](x)](https://example.org)
	 */
	private function image_events( WP_Experimental_HTML_Renderer_Options $options ): \Generator {
		foreach ( $this->group_events( $options ) as $kind => $value ) {
			if ( 'text' !== $kind ) {
				yield $kind => $value;
			}
		}
	}

	/** Allowing wrapping also protects literal line starts from becoming Markdown blocks. */
	public function flush( WP_Experimental_HTML_Renderer_Options $options, bool $allow_wrapping = false ): string {
		if ( $allow_wrapping && empty( $this->formats ) ) {
			// A final break alone would disqualify plain prose from the ASCII fast path.
			$parts = wrapped_text_lines( \rtrim( $this->buffer, " \t\f\r\n" ), $options->soft_line_wrap );
		} else {
			$events = $this->group_events( $options );
			$runs   = WP_Experimental_HTML_Renderer_Group::runs( $events, $options->display_mode );
			$parts  = $allow_wrapping ? wrapped_group_lines( $runs, $options->soft_line_wrap ) : $runs;
		}

		return self::join( $parts, $allow_wrapping ? "\n" : '' );
	}

	/**
	 * Join runs or wrapped lines as they arrive. A completed line may be empty.
	 *
	 *     <p>Before<br><br>After</p> → Before\n\nAfter
	 */
	private static function join( iterable $parts, string $separator = '' ): string {
		$text   = '';
		$prefix = '';
		foreach ( $parts as $part ) {
			$text  .= $prefix;
			$text  .= $part;
			$prefix = $separator;
		}
		return $text;
	}

	/**
	 * Replay format events one group at a time. Completed siblings are released
	 * even when their parent is still open. Keep the last direct text slice
	 * until we know whether its trailing whitespace belongs outside the closer.
	 *
	 * Open and close events carry a group. Text is subject to escaping,
	 * while literal code and image descriptions pass through unchanged.
	 *
	 * @return \Generator<string, string|WP_Experimental_HTML_Renderer_Group>
	 */
	private function group_events( WP_Experimental_HTML_Renderer_Options $options ): \Generator {
		$active      = array();
		$pending     = '';
		$offsets     = $this->format_offsets;
		$indices     = $this->format_indices;
		$formats     = $this->formats;
		$sole_image  = $this->is_sole_image();
		$was_at      = 0;
		$length      = \strlen( $this->buffer );
		$quote_depth = 0;
		$syntax      = array(
			'bolding'      => array( '**' ),
			'emphasizing'  => array( '_' ),
			'monospacing'  => array( '`' ),
			'quoting'      => array( '“', '”', '‘', '’' ),
			'striking-out' => array( '~~' ),
		);

		for ( $i = 0; $i < \count( $offsets ); $i++ ) {
			$at     = $offsets[ $i ];
			$state  = $at < 0 ? 'exiting' : 'entering';
			$at     = $at < 0 ? ~$at : $at;
			$index  = $indices[ $i ];
			$format = $formats[ $index ];

			if ( 'exiting' === $state && $this->shares_delimiters( $i ) ) {
				++$i;
				continue;
			}

			if ( $at > $was_at ) {
				if ( '' !== $pending ) {
					yield 'text' => $pending;
				}
				$pending = \substr( $this->buffer, $was_at, $at - $was_at );
				if ( $sole_image ) {
					/*
					 * Discard incidental spaces around an image but retain explicit breaks.
					 *
					 *     <h2><br><img src=x alt=A></h2> → ## ⏎ ![A](x)
					 */
					$pending = \trim( $pending, " \t\f\r" );
				}
			}

			if ( isset( $this->empty_inline_spans[ $index ] ) && ( ! $sole_image || $this->empty_inline_spans[ $index ] ) ) {
				goto next;
			}

			if ( 'exiting' === $state ) {
				if ( 'quoting' === ( $format->type ?? null ) ) {
					--$quote_depth;
				}
				$group = \array_pop( $active );
				if ( null === $group ) {
					goto next;
				}
				/*
				 * A delimiter after whitespace cannot close the span. Move a trailing
				 * line break or nonbreaking space outside the closing delimiter.
				 * A child may have supplied all the content before this slice.
				 *
				 *     <em>old<br></em>new → _old_\nnew
				 *     <b>old&nbsp;</b>new → **old**\u{00A0}new
				 *     <b><i>old</i><br></b>new → **_old_**\nnew
				 */
				if (
					'' !== $pending &&
					\in_array( $group->close, array( '*', '**', '_', '~~' ), true ) &&
					\preg_match( '/[\n\x{a0}]+\z/u', $pending, $match )
				) {
					if ( $pending !== $match[0] ) {
						yield 'text' => \substr( $pending, 0, -\strlen( $match[0] ) );
					}
					$pending = $match[0];
				} elseif ( '' !== $pending ) {
					yield 'text' => $pending;
					$pending = '';
				}
				yield 'close' => $group;
				goto next;
			}

			if ( '' !== $pending ) {
				yield 'text' => $pending;
				$pending = '';
			}
			if ( 'monospacing' === ( $format->type ?? null ) && ! $sole_image ) {
				$i  = yield from $this->code_events( $i, $options );
				$at = isset( $offsets[ $i ] ) ? ~$offsets[ $i ] : $length;
				goto next;
			}
			$group = new WP_Experimental_HTML_Renderer_Group( $format );
			if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Generic ) {
				$type = $format->type;
				if ( 'quoting' === $type ) {
					$quote        = 2 * ( $quote_depth++ % 2 );
					$group->open  = $syntax['quoting'][ $quote ];
					$group->close = $syntax['quoting'][ $quote + 1 ];
				} else {
					if ( 'subscripting' === $type || 'superscripting' === $type ) {
						$group->open  = 'subscripting' === $type ? '_(' : '^(';
						$group->close = ')';
					} else {
						$group->open = $syntax[ $type ][0];
						if ( 'emphasizing' === $type ) {
							$this->select_emphasis( $group, $i, $options );
						} elseif ( 'bolding' === $type || 'striking-out' === $type ) {
							$group->escapes = $group->open[0];
						}
						$group->close = $group->open;
					}
				}
			} elseif ( $format instanceof WP_Experimental_HTML_Renderer_Format_Link ) {
				// Unsupported links retain their label as wrappable content.
				$group->destination = $this->link_destination( $format, $options );
				$group->atomic      = null !== $group->destination;
			} elseif ( $format instanceof WP_Experimental_HTML_Renderer_Format_Image ) {
				if ( $sole_image ) {
					$group->atomic = true;
					$group->open  = '![';
					$group->close = '' !== $format->title
						? "]({$format->src_url} \"{$format->title}\")"
						: "]({$format->src_url})";
				} elseif ( '' !== $format->alt_text ) {
					$group->open  = '⌊';
					$group->close = '⌉';
				}
			}

			$active[] = $group;
			yield 'open' => $group;
			if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Image ) {
				yield 'literal' => $format->alt_text;
			}

			next:
			$was_at = $at;
		}

		if ( '' !== $pending ) {
			yield 'text' => $pending;
		}
		// A buffer can be flushed directly before its formats are released.
		if ( $was_at < $length ) {
			yield 'text' => \substr( $this->buffer, $was_at );
		}
		while ( ! empty( $active ) ) {
			yield 'close' => \array_pop( $active );
		}
	}

	/**
	 * Consume one code span and return its final closer to the event loop.
	 * Other formatting becomes literal text, including image descriptions.
	 * Joined spans share a fence, so backticks at the join count together.
	 *
	 *     <code>a<b>b</b>c</code> → `abc`
	 *     <code>a`</code><code>`b</code> → ```a``b```
	 *     <code>a<img src=x alt="b`c">d</code> → ``a⌊b`c⌉d``
	 *
	 * A link cannot be parsed inside backticks. On the first supported
	 * link, make the whole span one atomic group and fence its pieces
	 * separately. Only the current piece needs to wait for its last byte.
	 * The HTML processor closes an anchor before opening another.
	 *
	 *     <code>x<a href="https://e.test">y</a>z</code> → `x`[`y`](https://e.test)`z`
	 *
	 * @return \Generator<string, string|WP_Experimental_HTML_Renderer_Group, mixed, int>
	 */
	private function code_events( int $opener, WP_Experimental_HTML_Renderer_Options $options ): \Generator {
		$code_index   = $this->format_indices[ $opener ];
		$code         = new WP_Experimental_HTML_Renderer_Group( $this->formats[ $code_index ] );
		$code->atomic = true;
		$start        = $this->format_offsets[ $opener ];
		$prefix       = '';
		$link         = null;
		$split        = false;
		$count        = \count( $this->format_offsets );

		// A direct flush may end before release_format() supplies a closer.
		for ( $i = $opener + 1; $i <= $count; ++$i ) {
			$index  = $this->format_indices[ $i ] ?? $code_index;
			$offset = $this->format_offsets[ $i ] ?? ~\strlen( $this->buffer );
			$at     = $offset < 0 ? ~$offset : $offset;
			$format = $this->formats[ $index ];
			$last   = $index === $code_index;

			if ( $last ) {
				if ( $i < $count && $this->shares_delimiters( $i ) ) {
					$code_index = $this->format_indices[ ++$i ];
					continue;
				}
			} elseif ( $format instanceof WP_Experimental_HTML_Renderer_Format_Image ) {
				if ( $offset >= 0 && '' !== $format->alt_text ) {
					$prefix .= \substr( $this->buffer, $start, $at - $start ) . "⌊{$format->alt_text}⌉";
					$start   = $at;
				}
				continue;
			} elseif ( $format instanceof WP_Experimental_HTML_Renderer_Format_Link && ! isset( $this->empty_inline_spans[ $index ] ) ) {
				if ( $offset >= 0 ) {
					$destination = $this->link_destination( $format, $options );
					if ( null === $destination ) {
						continue;
					}
					if ( ! $split ) {
						$split = true;
						yield 'open' => $code;
					}
				} elseif ( $link?->format !== $format ) {
					continue;
				}
			} else {
				continue;
			}

			$literal = $prefix . \substr( $this->buffer, $start, $at - $start );
			if ( '' !== $literal ) {
				$piece = $split ? new WP_Experimental_HTML_Renderer_Group( $code->format ) : $code;
				$piece->set_code_delimiters( $literal );
				yield 'open' => $piece;
				yield 'literal' => $literal;
				yield 'close' => $piece;
			}
			unset( $literal );
			$start  = $at;
			$prefix = '';

			if ( null !== $link ) {
				yield 'close' => $link;
				$link = null;
			}
			if ( $last ) {
				if ( $split ) {
					yield 'close' => $code;
				}
				return $i;
			}
			if ( $offset >= 0 ) {
				$link              = new WP_Experimental_HTML_Renderer_Group( $format );
				$link->destination = $destination;
				$link->atomic      = true;
				yield 'open' => $link;
			}
		}
	}

	/**
	 * Adjacent spans with the same effect can share delimiters. Skip the
	 * closer and the next opener only if they meet at the same byte offset.
	 *
	 *     <b>a</b><strong>b</strong>  → **ab**
	 *     <b>a</b> <strong>b</strong> → **a** **b**
	 *
	 * The events must also be consecutive. An image occupies no bytes
	 * in the text buffer, but its description belongs outside both spans.
	 *
	 *     <b>a</b><img src=x alt=X><b>b</b> → **a**⌊X⌉**b**
	 */
	private function shares_delimiters( int $closer ): bool {
		if ( ( $this->format_offsets[ $closer + 1 ] ?? null ) !== ~$this->format_offsets[ $closer ] ) {
			return false;
		}

		$index = $this->format_indices[ $closer ];
		$next  = $this->format_indices[ $closer + 1 ];
		$type  = $this->formats[ $index ]->type ?? null;
		return ! isset( $this->empty_inline_spans[ $index ] ) &&
			! isset( $this->empty_inline_spans[ $next ] ) &&
			\in_array( $type, array( 'bolding', 'emphasizing', 'striking-out', 'monospacing' ), true ) &&
			$type === ( $this->formats[ $next ]->type ?? null );
	}

	/**
	 * Two word characters in the buffer may have Markdown syntax between
	 * them. A strong delimiter or code fence supplies punctuation. Prefer
	 * underscores there to avoid merging the emphasis with the asterisks.
	 * Either end may still require an asterisk for true intraword emphasis.
	 *
	 *     <b>a</b><em>b<b>c</b></em> → **a**_b**c**_
	 *     <b>a</b><em>b</em>c        → **a***b*c
	 *     <b>a</b><em>b*c*d</em>     → **a**_b\*c\*d_
	 */
	private function select_emphasis(
		WP_Experimental_HTML_Renderer_Group $group,
		int $opener,
		WP_Experimental_HTML_Renderer_Options $options
	): void {
		$closer = $this->emphasis_closer( $opener );
		$start  = $this->format_offsets[ $opener ];
		$end    = null === $closer ? \strlen( $this->buffer ) : ~$this->format_offsets[ $closer ];
		$left   = $this->inside_word( $start );
		$right  = $this->inside_word( $end );

		$group->escapes = '_';
		if ( ! $left && ! $right ) {
			return;
		}

		/*
		 * Only switch to underscores if both ends are safe. A literal
		 * underscore or an adjacent emphasis delimiter could join them.
		 *
		 *     b_<em>a</em><b>c</b> → b_*a***c**
		 */
		$before = $this->adjacent_style( $opener, $options );
		$after  = null === $closer ? null : $this->adjacent_style( $closer, $options );
		if (
			( 'bolding' !== $before && 'bolding' !== $after ) ||
			( $left && 'bolding' !== $before && 'monospacing' !== $before ) ||
			( $right && 'bolding' !== $after && 'monospacing' !== $after ) ||
			'emphasizing' === $before || 'emphasizing' === $after ||
			( null === $before && $start > 0 && '_' === $this->buffer[ $start - 1 ] ) ||
			( null === $after && '_' === ( $this->buffer[ $end ] ?? '' ) )
		) {
			$group->open    = '*';
			$group->escapes = '*';
		} else {
			// The alternate spelling must still protect literal stars.
			$group->escapes = '_*';
		}
	}

	/**
	 * Look outward through events that emit nothing at this boundary.
	 * A repeated strong inside an active one never emits another delimiter.
	 *
	 *     <em>a<b>b</b></em><i></i><b>c</b> → _a**b**_**c**
	 */
	private function adjacent_style( int $event, WP_Experimental_HTML_Renderer_Options $options ): ?string {
		$offset = $this->format_offsets[ $event ];
		$step   = $offset < 0 ? 1 : -1;
		$at     = $offset < 0 ? ~$offset : $offset;
		for ( $i = $event + $step; isset( $this->format_offsets[ $i ] ); $i += $step ) {
			$other = $this->format_offsets[ $i ];
			if ( ( $other < 0 ? ~$other : $other ) !== $at ) {
				break;
			}
			$index  = $this->format_indices[ $i ];
			$format = $this->formats[ $index ];
			if ( isset( $this->empty_inline_spans[ $index ] ) ||
				( $format instanceof WP_Experimental_HTML_Renderer_Format_Link && null === $this->link_destination( $format, $options ) ) ||
				( $format instanceof WP_Experimental_HTML_Renderer_Format_Image && '' === $format->alt_text )
			) {
				continue;
			}
			if ( $other === ~$offset ) {
				return $format->type ?? null;
			}
			// Shared siblings emit neither the closer nor the next opener.
			$closer = $step > 0 ? $i : $i - 1;
			if ( $closer < 0 || ! $this->shares_delimiters( $closer ) ) {
				break;
			}
			$i += $step;
		}
		return null;
	}

	private function link_destination( WP_Experimental_HTML_Renderer_Format_Link $format, WP_Experimental_HTML_Renderer_Options $options ): ?string {
		$url = WP_Experimental_HTML_Renderer_Format_Link::normalize( $format->url, $options->base_url );
		return \str_starts_with( $url, 'http://' ) || \str_starts_with( $url, 'https://' ) ? $url : null;
	}

	/**
	 * Look ahead to the last shared emphasis closer before emitting the opener.
	 * Only outer emphasis needs delimiters. Its ranges are disjoint, so no
	 * event gets scanned twice by this lookahead.
	 *
	 *     <em>a</em><em>b</em>  → _ab_
	 *     <em>a</em><em>b</em>s → *ab*s
	 */
	private function emphasis_closer( int $opener ): ?int {
		$index = $this->format_indices[ $opener ];
		for ( $i = $opener + 1; $i < \count( $this->format_indices ); ++$i ) {
			if ( $this->format_indices[ $i ] !== $index ) {
				continue;
			}
			if ( ! $this->shares_delimiters( $i ) ) {
				return $i;
			}
			$index = $this->format_indices[ ++$i ];
		}
		return null;
	}

	/**
	 * Underscores cannot delimit emphasis between two word characters.
	 * Either boundary can require asterisks for both ends of the span.
	 *
	 *     <em>word</em>   → _word_
	 *     <em>word</em>s  → *word*s
	 *     pre<em>fix</em> → pre*fix*
	 */
	private function inside_word( int $at ): bool {
		return 1 === \preg_match( '/\G(?<=[\p{L}\p{M}\p{N}])[\p{L}\p{M}\p{N}]/u', $this->buffer, $unused, 0, $at );
	}

	/** A single image may still be enclosed in a link or other format. */
	public function is_sole_image(): bool {
		return null !== $this->sole_image_index;
	}

	public function is_empty(): bool {
		return ! $this->has_non_whitespace_content();
	}

	public function has_non_whitespace_content(): bool {
		return $this->has_content;
	}
}
