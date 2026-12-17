<?php
/**
 * State of the WordPress fakes used by the unit tests.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

/**
 * Options, transients and the next HTTP answers, reset before each test.
 */
final class Wp {

	/** @var array<string, mixed> */
	public static array $options = array();

	/** @var array<string, mixed> */
	public static array $transients = array();

	/** @var list<array<string, mixed>|\WP_Error> Answers returned by wp_safe_remote_request(), in order. */
	public static array $http_answers = array();

	/** @var list<array{url: string, args: array<string, mixed>}> Requests the plugin sent. */
	public static array $http_requests = array();

	/** @var mixed What the cart fake's get_total( 'edit' ) returns (WooCommerce returns a float); null: no cart. */
	public static mixed $cart_total = null;

	public static function reset(): void {
		self::$cart_total    = null;
		self::$options       = array();
		self::$transients    = array();
		self::$http_answers  = array();
		self::$http_requests = array();
		$_POST               = array();
	}
}
