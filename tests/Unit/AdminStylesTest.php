<?php
/**
 * The settings header wraps on a narrow screen instead of squeezing its text column.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AdminStylesTest extends TestCase {

	/**
	 * The declarations of the first rule with this exact selector inside $css.
	 */
	private static function rule( string $css, string $selector ): string {
		$at = strpos( $css, $selector . ' {' );
		self::assertNotFalse( $at, $selector );
		$end = strpos( $css, '}', $at );
		return substr( $css, $at, (int) $end - $at );
	}

	public function test_the_settings_header_wraps_and_stacks_its_text_on_a_narrow_screen(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin.css' );

		self::assertStringContainsString( 'flex-wrap: wrap', self::rule( $css, '.liddie-admin-header' ) );
		self::assertStringContainsString( 'min-width: 0', self::rule( $css, '.liddie-admin-header__text' ) );

		$at = strpos( $css, '@media screen and (max-width: 782px)' );
		self::assertNotFalse( $at, 'a rule for the WordPress mobile admin breakpoint' );
		$narrow = substr( $css, $at );
		$text   = self::rule( $narrow, '.liddie-admin-header__text' );
		self::assertStringContainsString( 'flex-basis: 100%', $text, 'the text takes the full width under the logo' );
		self::assertStringContainsString( 'border-left: 0', $text );
	}

	public function test_an_order_panel_value_breaks_between_words_and_only_a_long_id_anywhere(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin.css' );
		$dd  = self::rule( $css, '.liddie-order-panel__list dd' );

		self::assertStringNotContainsString( 'break-all', $dd, 'break-all splits "17.50" into "17.5" and "0"' );
		self::assertStringContainsString( 'overflow-wrap: anywhere', $dd, 'a payment id longer than the column still wraps' );
	}
}
