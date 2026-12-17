<?php

namespace WordPress\Experiments\HtmlToMarkdown;

function line_wrap( string $text, int $soft_limit ): array {
	return \iterator_to_array( wrapped_text_lines( $text, $soft_limit ), false );
}

/** Yield a line as soon as its ending is known. */
function wrapped_text_lines( string $text, int $soft_limit ): \Generator {
	/*
	 * Each printable ASCII byte occupies one column, so we can start looking
	 * for a single space at the soft limit. The space determines the cut.
	 * An ASCII space can never occur inside a multibyte UTF-8 character.
	 *
	 * At a soft limit of 5, the second example needs ICU word boundaries.
	 *
	 *     <p>abc xy def</p>  → abc xy\ndef
	 *     <p>abc 猫犬 def</p> → abc 猫\n犬 def
	 */
	if ( '' === $text || ' ' === $text[0] || \str_contains( $text, '  ' ) || \preg_match( '/[^\x20-\x7E]/', $text ) ) {
		yield from wrapped_group_lines( array( 'text' => $text ), $soft_limit );
		return;
	}

	$start  = 0;
	$length = \strlen( $text );
	$limit  = \max( 1, $soft_limit );
	while ( $start < $length ) {
		$end = $limit <= $length - $start ? \strpos( $text, ' ', $start + $limit - 1 ) : false;
		while ( false !== $end && has_odd_backslashes_before( $text, $end ) ) {
			$end = \strpos( $text, ' ', $end + 1 );
		}
		$end = false === $end ? $length : $end;
		yield paragraph_line( \substr( $text, $start, $end - $start ), true, 0 !== $start );
		$start = $end + 1;
	}
}

/**
 * An odd backslash suffix would escape a newly inserted line ending.
 * Keep the separating space and try the next boundary, even past the limit.
 * The byte offset is immediately after the suffix. At a soft limit of 5,
 *
 *     <p>ab \ cd ef</p> → ab \ cd\nef
 *
 * Forced breaks and the end of the input keep their existing behavior.
 */
function has_odd_backslashes_before( string $text, int $at ): bool {
	$start = $at;
	while ( $start > 0 && '\\' === $text[ $start - 1 ] ) {
		--$start;
	}
	return 1 === ( $at - $start ) % 2;
}

/**
 * Protect literal markers once wrapping has determined the line starts.
 * At a soft limit of 8, the breadcrumb separator would start a quote.
 *
 *     <p>Settings &gt; General</p> → Settings\n\> General
 */
function paragraph_line( string $line, bool $literal, bool $continuation ): string {
	if ( ! $literal ) {
		return $line;
	}

	/*
	 * Markdown allows up to three leading spaces before these block markers.
	 * In both patterns, \G anchors the match at the resulting byte offset.
	 */
	$at = \strspn( $line, ' ', 0, 3 );

	/*
	 * A line of one or more consecutive equal signs or hyphens can turn
	 * the preceding paragraph into a Setext heading. A thematic break
	 * requires at least three asterisks, underscores, or hyphens. Spaces
	 * and tabs may separate them, but \1 requires the same marker throughout.
	 * In both cases only spaces or tabs may remain before the end of the line (\z).
	 *
	 *     <p>Label<br>===</p>     → Label\n\===
	 *     <p>Label<br>---</p>     → Label\n\---
	 *     <p>Label<br>--- end</p> → Label\n--- end
	 *     <p>_ _ _</p>            → \_ _ _
	 *     <p>***</p>              → \***
	 *     <p>**_</p>              → **_
	 */
	if ( \preg_match( '/\G(?:=+|-+|([*_-])(?:[ \t]*+\1){2,})[ \t]*\z/', $line, offset: $at ) ) {
		return \substr_replace( $line, '\\', $at, 0 );
	}

	/*
	 * These prefixes can start a block even when more text follows.
	 * A blockquote marker or a fence of three or more backticks or tildes
	 * needs no separating space. For ATX headings (one to six hashes) and
	 * list markers, the lookahead requires a space, tab, or end of line.
	 *
	 *     <p>&gt;quote</p> → \>quote
	 *     <p>```js</p>     → \```js
	 *     <p>~~~php</p>    → \~~~php
	 *     <p>### Title</p> → \### Title
	 *     <p>#tag</p>      → #tag
	 *     <p>+ item</p>    → \+ item
	 *
	 * An ordered marker has one to nine digits followed by a period or
	 * closing parenthesis. After the digits, \K resets the reported match
	 * start so the captured byte offset points to the punctuation to escape.
	 *
	 *     <p>Intro<br>1. Item</p> → Intro\n1\. Item
	 *     <p>Intro<br>2) Item</p> → Intro\n2\) Item
	 *     <p>Intro<br>1.5</p>     → Intro\n1.5
	 */
	if ( \preg_match( '/\G(?:>|`{3}|~{3}|(?:#{1,6}|[-+*]|[0-9]{1,9}\K[.)])(?=[ \t]|\z))/', $line, $match, PREG_OFFSET_CAPTURE, $at ) ) {
		/*
		 * Only an ordered marker shifts the match past $at. Preserve possible
		 * list numbering at the start of a paragraph. On a continuation line,
		 * escape the punctuation so wrapping cannot introduce a new list.
		 *
		 *     <p>1. Item</p> → 1. Item
		 */
		if ( ! $continuation && $match[0][1] !== $at ) {
			return $line;
		}
		return \substr_replace( $line, '\\', $match[0][1], 0 );
	}
	return $line;
}

function wrap_groups( iterable $runs, int $soft_limit ): array {
	return \iterator_to_array( wrapped_group_lines( $runs, $soft_limit ), false );
}

/** Only ordinary runs need word boundaries. An oversized link may exceed the soft limit. */
function wrapped_group_lines( iterable $runs, int $soft_limit ): \Generator {
	$bi           = null;
	$continuation = false;
	$line         = '';
	$width        = 0;
	$previous     = null;
	$literal      = false;

	foreach ( $runs as $kind => $text ) {
		$plain = 'text' === $kind;
		if ( $plain ) {
			$bi ??= \IntlBreakIterator::createWordInstance( \locale_get_default() );
			$bi->setText( $text );
			$parts = $bi->getPartsIterator();
		} else {
			$parts = array( $text );
		}

		foreach ( $parts as $part ) {
			/*
			 * A format boundary can fall inside a word. At a soft limit of 3,
			 * keep the rest of the word and its punctuation on the same line.
			 *
			 *     pre<b>fix</b>, next → pre**fix**,\nnext
			 */
			$bytes = \strlen( $part );
			$break = $plain && "\n" === $part;
			$space = $plain && ( ' ' === $part || ( ' ' === $part[0] && \strspn( $part, ' ' ) === $bytes ) );
			$adjacent = 'atomic' === $previous && 'atomic' === $kind;
			$ideograph = $plain && $bytes > 1 && \IntlBreakIterator::WORD_IDEO <= $bi->getRuleStatus();
			if ( $break || (
				'' !== $line &&
				( $space || $adjacent || ( $ideograph && 'ideograph' === $previous ) ) &&
				$width + ( $space ? $bytes : 0 ) >= $soft_limit &&
				( ! $space || ! has_odd_backslashes_before( $line, \strlen( $line ) ) )
			) ) {
				yield paragraph_line( $line, $literal, $continuation );
				$continuation = true;
				$line         = '';
				$width        = 0;
				if ( $break || $space ) {
					$previous = null;
					continue;
				}
			}

			if ( '' === $line || ( $literal && ! $plain && '' === \trim( $line, ' ' ) ) ) {
				$literal = $plain;
			}
			$line    .= $part;
			$width   += 1 === $bytes || $space ? $bytes : \mb_strwidth( $part );
			$previous = $ideograph ? 'ideograph' : $kind;
		}
	}
	if ( '' !== $line ) {
		yield paragraph_line( $line, $literal, $continuation );
	}
}
