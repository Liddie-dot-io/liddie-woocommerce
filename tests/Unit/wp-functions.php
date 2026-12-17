<?php
/**
 * Minimal WordPress function and class fakes for unit tests.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

use Liddie\WooCommerce\Tests\Unit\Wp;

// phpcs:disable

class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string { return $this->message; }
	public function get_error_code(): string { return $this->code; }
}

class WP_REST_Request {
	/** @param array<string, list<string>|mixed> $headers */
	public function __construct( private array $headers = array() ) {}
	/** @return array<string, mixed> */
	public function get_headers(): array { return $this->headers; }
}

class WC_Cart {
	public function get_total( string $context = 'view' ): mixed { return Wp::$cart_total; }
}

/** The WooCommerce main object, with a cart only while Wp::$cart_total is set. */
function WC(): object {
	return new class() {
		public ?WC_Cart $cart;
		public function __construct() { $this->cart = null === Wp::$cart_total ? null : new WC_Cart(); }
	};
}

function __( string $text, string $domain = 'default' ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_attr__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_url( string $url ): string { return $url; }
function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( string $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $value ) ) ?? '' ); }
function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
function get_query_var( string $name, mixed $default_value = '' ): mixed { return $default_value; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function checked( mixed $checked, mixed $current = true, bool $display = true ): string { return (string) $checked === (string) $current ? " checked='checked'" : ''; }
function disabled( mixed $disabled, mixed $current = true, bool $display = true ): string { return (string) $disabled === (string) $current ? " disabled='disabled'" : ''; }

function get_option( string $name, mixed $default_value = false ): mixed {
	return array_key_exists( $name, Wp::$options ) ? Wp::$options[ $name ] : $default_value;
}
function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
	Wp::$options[ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( Wp::$options[ $name ] );
	return true;
}
function get_transient( string $name ): mixed { return Wp::$transients[ $name ] ?? false; }
function delete_transient( string $name ): bool {
	unset( Wp::$transients[ $name ] );
	return true;
}
function set_transient( string $name, mixed $value, int $ttl = 0 ): bool {
	Wp::$transients[ $name ] = $value;
	return true;
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
/** @param array<string, mixed> $args */
function wp_safe_remote_request( string $url, array $args = array() ): array|WP_Error {
	Wp::$http_requests[] = array( 'url' => $url, 'args' => $args );
	$answer = array_shift( Wp::$http_answers );
	if ( null === $answer ) {
		throw new LogicException( 'The test did not queue an HTTP answer' );
	}
	return $answer;
}
function wp_remote_retrieve_response_code( mixed $response ): int|string {
	return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
}
function wp_remote_retrieve_body( mixed $response ): string {
	return is_array( $response ) && is_string( $response['body'] ?? null ) ? $response['body'] : '';
}

function get_woocommerce_currency(): string {
	$currency = Wp::$options['woocommerce_currency'] ?? 'EUR';
	return is_string( $currency ) ? $currency : 'EUR';
}
function plugins_url( string $path = '', string $plugin = '' ): string { return 'http://127.0.0.1/wp-content/plugins/liddie-for-woocommerce/' . ltrim( $path, '/' ); }
function wc_get_price_decimals(): int {
	$decimals = Wp::$options['woocommerce_price_num_decimals'] ?? 2;
	return is_int( $decimals ) ? $decimals : 2;
}
function wc_get_checkout_url(): string { return 'http://127.0.0.1/checkout/'; }
