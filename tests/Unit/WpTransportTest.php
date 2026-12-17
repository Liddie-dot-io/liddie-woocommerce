<?php
/**
 * The WordPress transport keeps the SDK's transport guarantees.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Http\WpTransport;
use LiddieWooCommerce\Vendor\Liddie\Http\TransportException;
use PHPUnit\Framework\TestCase;

final class WpTransportTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
	}

	public function test_refuses_plain_http_without_sending(): void {
		$this->expectException( TransportException::class );
		try {
			( new WpTransport() )->send( 'GET', 'http://api.liddie.io/api/v1/payments', array(), null, 10.0 );
		} finally {
			self::assertSame( array(), Wp::$http_requests );
		}
	}

	public function test_never_follows_redirects_and_verifies_tls(): void {
		Wp::$http_answers[] = array( 'response' => array( 'code' => 302 ), 'body' => '' );
		$answer             = ( new WpTransport() )->send( 'get', 'https://api.liddie.io/x', array( 'User-Agent' => 'liddie-php/0.1.0' ), null, 0.2 );
		self::assertSame( array( 302, '' ), $answer );
		$args = Wp::$http_requests[0]['args'];
		self::assertSame( 0, $args['redirection'] );
		self::assertTrue( $args['sslverify'] );
		self::assertTrue( $args['reject_unsafe_urls'] );
		self::assertSame( 'GET', $args['method'] );
		self::assertSame( 1.0, $args['timeout'] );
		self::assertSame( 'liddie-php/0.1.0', $args['user-agent'] );
		self::assertArrayNotHasKey( 'body', $args );
	}

	public function test_network_errors_are_generic_and_never_carry_the_key(): void {
		Wp::$http_answers[] = new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host with Authorization: Bearer lid_test_abc' );
		try {
			( new WpTransport() )->send( 'GET', 'https://api.liddie.io/x', array( 'Authorization' => 'Bearer lid_test_abc' ), null, 10.0 );
			self::fail( 'Expected a TransportException' );
		} catch ( TransportException $e ) {
			self::assertSame( 'Network error', $e->getMessage() );
		}
	}

	public function test_timeouts_are_reported_as_timeouts(): void {
		Wp::$http_answers[] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds' );
		$this->expectExceptionMessage( 'Request timed out' );
		( new WpTransport() )->send( 'GET', 'https://api.liddie.io/x', array(), null, 10.0 );
	}

	public function test_observer_sees_the_answer_but_not_the_headers(): void {
		$seen               = array();
		Wp::$http_answers[] = array( 'response' => array( 'code' => 200 ), 'body' => '{"status":"FINISHED"}' );
		$transport          = new WpTransport(
			static function ( mixed ...$args ) use ( &$seen ): void {
				$seen = $args;
			}
		);
		$transport->send( 'GET', 'https://api.liddie.io/x', array( 'Authorization' => 'Bearer lid_test_abc' ), null, 10.0 );
		self::assertSame( array( 'GET', 'https://api.liddie.io/x', 200, '{"status":"FINISHED"}' ), $seen );
		self::assertStringNotContainsString( 'lid_test', implode( '|', array_map( 'strval', $seen ) ) );
	}

	public function test_a_lying_response_without_a_status_becomes_zero_not_success(): void {
		Wp::$http_answers[] = array( 'response' => array(), 'body' => array( 'not a string' ) );
		self::assertSame( array( 0, '' ), ( new WpTransport() )->send( 'GET', 'https://api.liddie.io/x', array(), null, 10.0 ) );
	}
}
