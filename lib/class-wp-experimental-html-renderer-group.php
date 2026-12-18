<?php

namespace WordPress\Experiments\HtmlToMarkdown;

/**
 * One active format, from its opening delimiter to the matching close.
 *
 * @internal
 */
class WP_Experimental_HTML_Renderer_Group {
	/** Literal punctuation protected by the selected spelling. */
	public string $escapes = '';
	private array $inherited_escapes;
	public string $open = '';
	public string $close = '';
	public bool $atomic = false;
	public ?string $destination = null;

	public function __construct( public WP_Experimental_HTML_Renderer_Format $format ) {}

	/**
	 * Use more backticks than the longest run in the literal. Pad both
	 * ends if a literal backtick would merge with either delimiter.
	 *
	 *     <code>a`b</code> → ``a`b``
	 *     <code>`a`</code> → `` `a` ``
	 */
	public function set_code_delimiters( string $literal ): void {
		$length = 1;
		$at     = 0;
		while ( false !== ( $at = \strpos( $literal, '`', $at ) ) ) {
			$run    = \strspn( $literal, '`', $at );
			$length = \max( $length, $run + 1 );
			$at    += $run;
		}
		/*
		 * A final newline will end in a space, whether normalized by the
		 * Markdown parser or represented by "⏎ " in a heading. Pad both
		 * edges before the parser can strip a significant leading space.
		 *
		 *     <h2><pre> x<br></pre></h2> → ## `  x⏎  `
		 */
		$ends_in_space = \str_ends_with( $literal, ' ' ) || \str_ends_with( $literal, "\n" );
		$padding       = \str_starts_with( $literal, '`' ) || \str_ends_with( $literal, '`' ) ||
			( \str_starts_with( $literal, ' ' ) && $ends_in_space && '' !== \trim( $literal, ' ' ) );
		$ticks = \str_repeat( '`', $length );
		$this->open = $padding ? $ticks . ' ' : $ticks;
		$this->close = $padding ? ' ' . $ticks : $ticks;
	}

	/**
	 * Each balanced 'open' and 'close' pair carries the same fresh group.
	 * Escape 'text' using the active delimiters and pass 'literal' through.
	 * Keep an atomic group's serialized content until its matching close.
	 *
	 *     <a href="https://example.org"><b>one</b> two</a>
	 *     After </b> the link holds "[**one**" and the bold group can go.
	 *
	 * @param iterable<string, string|self> $events Group boundaries, text and literals.
	 * @return \Generator<string, string> Text, paired syntax and atomic runs.
	 */
	public static function runs( iterable $events, string $display_mode ): \Generator {
		$replacements = 'presentation' === $display_mode
			? array( '*' => '＊', '_' => '＿', '~' => '～' )
			: array( '*' => '\*', '_' => '\_', '~' => '\~' );

		$escapes = array();
		$depth   = 0;
		$text    = '';
		$atomic  = null;

		foreach ( $events as $kind => $value ) {
			if ( 'text' === $kind || 'literal' === $kind ) {
				$text .= 'literal' === $kind || empty( $escapes ) ? $value : \strtr( $value, $escapes );
				continue;
			}

			$group = $value;
			if ( 'open' === $kind ) {
				/*
				 * An inner span inherits the enclosing delimiters. Restore the
				 * previous escapes when leaving the span. In syntax mode,
				 * the asterisk still needs escaping after the emphasis ends.
				 *
				 *     <b><em>a*b_c</em> d*</b> → **_a\*b\_c_ d\***
				 */
				$group->inherited_escapes = $escapes;
				for ( $i = 0; $i < \strlen( $group->escapes ); ++$i ) {
					$char = $group->escapes[ $i ];
					$escapes[ $char ] = $replacements[ $char ];
				}

				/*
				 * A top-level format starts a new run even if it has no Markdown
				 * syntax. Within a group, keep adjacent prose together for ICU.
				 *
				 *     <b>one<a href="#local">two</a></b> → **onetwo**
				 */
				if ( null === $atomic && '' !== $text && ( 0 === $depth || $group->atomic || '' !== $group->open ) ) {
					yield 'text' => $text;
					$text = '';
				}
				++$depth;
				if ( null === $atomic && $group->atomic ) {
					$atomic = $group;
				}
				if ( null !== $atomic ) {
					$text .= null !== $group->destination ? '[' : $group->open;
				} elseif ( '' !== $group->open ) {
					yield 'open' => $group->open;
				}
				continue;
			}

			--$depth;
			$escapes = $group->inherited_escapes;
			if ( null !== $atomic ) {
				$text .= null !== $group->destination ? "]({$group->destination})" : $group->close;
				if ( $group === $atomic ) {
					yield 'atomic' => $text;
					$text   = '';
					$atomic = null;
				}
			} elseif ( '' !== $group->close ) {
				if ( '' !== $text ) {
					yield 'text' => $text;
					$text = '';
				}
				yield 'close' => $group->close;
			}
		}

		if ( '' !== $text ) {
			yield 'text' => $text;
		}
	}
}
