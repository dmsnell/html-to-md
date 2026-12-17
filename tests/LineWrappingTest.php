<?php

use PHPUnit\Framework\TestCase;
use function WordPress\Experiments\HtmlToMarkdown\line_wrap;
use function WordPress\Experiments\HtmlToMarkdown\wrap_groups;
use function WordPress\Experiments\HtmlToMarkdown\wrapped_group_lines;

class LineWrappingTest extends TestCase {
	public function test_soft_wrap_skips_an_odd_backslash_suffix(): void {
		for ( $count = 1; $count <= 4; ++$count ) {
			$prefix   = 'ab ' . str_repeat( '\\', $count );
			$expected = $count % 2 ? array( $prefix . ' cd', 'ef' ) : array( $prefix, 'cd ef' );
			$text     = $prefix . ' cd ef';
			$this->assertSame( $expected, line_wrap( $text, $count + 4 ) );
			$this->assertSame( $expected, wrap_groups( array( 'text' => $text ), $count + 4 ) );
		}
	}

	public function test_backslash_wrap_waits_for_a_safe_boundary(): void {
		foreach ( array(
			array( 'ab \ cd\ ef gh', 5, array( 'ab \ cd\ ef', 'gh' ) ),
			array( 'ab \ cd', 5, array( 'ab \ cd' ) ),
			array( "ab \\\ncd", 5, array( 'ab \\', 'cd' ) ),
			array( 'ab \\', 5, array( 'ab \\' ) ),
			array( str_repeat( 'x', 78 ) . '\ abc', 80, array( str_repeat( 'x', 78 ) . '\ abc' ) ),
		) as list( $text, $limit, $expected ) ) {
			$this->assertSame( $expected, line_wrap( $text, $limit ) );
			$this->assertSame( $expected, wrap_groups( array( 'text' => $text ), $limit ) );
		}
	}

	public function test_completed_lines_do_not_wait_for_later_runs(): void {
		$read_next = false;
		$runs = static function () use ( &$read_next ) {
			yield 'text' => "\n";
			$read_next = true;
			yield 'text' => "1. first\n\n2. last";
		};

		$lines = wrapped_group_lines( $runs(), 80 );
		$this->assertSame( '', $lines->current() );
		$this->assertFalse( $read_next );
		$this->assertSame(
			array( '', '1\. first', '', '2\. last' ),
			iterator_to_array( $lines, false )
		);
	}

	public function test_wrapping_preserves_utf8_graphemes(): void {
		$examples = array(
			'a é € 🌍 z',
			"café cafe\u{0301} end",
			'abc 猫犬 def',
			'👩🏽‍💻 🇵🇱 👨‍👩‍👧‍👦',
			str_repeat( 'a', 78 ) . 'é 猫 🌍',
		);
		$limits = array_merge( range( -1, 20 ), array( 79, 80, 81, PHP_INT_MAX ) );

		foreach ( $examples as $text ) {
			preg_match_all( '/\X/u', $text, $original );
			foreach ( $limits as $limit ) {
				$message = "Width {$limit} for {$text}";
				$actual  = array();
				foreach ( line_wrap( $text, $limit ) as $i => $line ) {
					$this->assertTrue( mb_check_encoding( $line, 'UTF-8' ), $message );

					// Restore a consumed space only at a break. Ideographs can wrap without one.
					if ( $i > 0 && ' ' === ( $original[0][ count( $actual ) ] ?? null ) ) {
						$actual[] = ' ';
					}

					// Segment each line separately so rejoining cannot hide a split cluster.
					preg_match_all( '/\X/u', $line, $clusters );
					array_push( $actual, ...$clusters[0] );
				}
				$this->assertSame( $original[0], $actual, $message );
			}
		}
	}

	public function test_plain_text_matches_general_wrapper(): void {
		$examples = array(
			'',
			' one  two ',
			'one two ',
			'one.two three-four five',
			'a > b # title --- * ** 1. 2) end',
			'foo/bar https://example.org/?q=a+b last',
			'ab \ cd\ ef gh',
			'ab ' . str_repeat( '\\', 2 ) . ' cd ef',
			'one ' . str_repeat( 'a', 120 ),
			"one\ntwo",
			'one 猫犬 two',
			"e\u{0301} café",
		);

		foreach ( $examples as $text ) {
			foreach ( array_merge( range( -1, 20 ), array( 80, PHP_INT_MAX ) ) as $limit ) {
				$this->assertSame(
					wrap_groups( array( 'text' => $text ), $limit ),
					line_wrap( $text, $limit ),
					"Width {$limit} for {$text}"
				);
			}
		}
	}
}
