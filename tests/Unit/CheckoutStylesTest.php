<?php
/**
 * Coin tiles break a long name between words, never inside "(Polygon)", on a phone.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CheckoutStylesTest extends TestCase {

	/**
	 * The declarations of the first rule with this exact selector inside $css.
	 */
	private static function rule( string $css, string $selector ): string {
		$at = strpos( $css, $selector . ' {' );
		self::assertNotFalse( $at, $selector );
		$end = strpos( $css, '}', $at );
		return substr( $css, $at, (int) $end - $at );
	}

	public function test_a_wide_payment_box_wraps_tiles_to_a_second_row_instead_of_squeezing_them(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/checkout.css' );

		$at = strpos( $css, '@container (min-width: 480px)' );
		self::assertNotFalse( $at, 'a rule for a wide payment box' );
		$wide = self::rule( substr( $css, $at ), '.liddie-currencies' );
		self::assertMatchesRegularExpression( '/minmax\((\d+)px, 1fr\)/', $wide );
		preg_match( '/minmax\((\d+)px, 1fr\)/', $wide, $m );
		// Six coins in the classic checkout's 930px box at 1280px: at most five per row.
		self::assertGreaterThanOrEqual( 176, (int) $m[1], 'tiles narrower than this squeeze a name into three lines' );
		self::assertLessThan( 6, intdiv( 930 + 8, (int) $m[1] + 8 ) );
		// Phones keep two short tiles per row.
		self::assertStringContainsString( 'minmax(min(100%, 132px), 1fr)', self::rule( $css, '.liddie-currencies' ) );
	}

	public function test_a_coin_name_breaks_between_words_and_narrow_tiles_tighten(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/checkout.css' );

		self::assertStringNotContainsString( 'overflow-wrap: anywhere', $css, 'anywhere splits "(Polygon)" into "(Polygon" and ")"' );
		self::assertStringContainsString( 'overflow-wrap: break-word', self::rule( $css, '.liddie-currency__text' ) );
		self::assertStringContainsString( 'container-type: inline-size', self::rule( $css, '.liddie-checkout' ) );

		$at = strpos( $css, '@container (max-width: 300px)' );
		self::assertNotFalse( $at, 'a rule for a narrow payment box' );
		$narrow = substr( $css, $at );
		self::assertStringContainsString( 'column-gap: 6px', self::rule( $narrow, '.liddie-currency' ) );
	}
}
