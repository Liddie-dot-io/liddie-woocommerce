<?php
/**
 * The plugin compiles without deprecations on every supported PHP, including 8.6.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Webhook\WebhookController;
use PHPUnit\Framework\TestCase;

final class PhpCompatibilityTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	public function test_the_webhook_route_keeps_its_public_address(): void {
		self::assertSame( 'liddie/v1', WebhookController::REST_NAMESPACE );
		self::assertSame( '/webhook', WebhookController::ROUTE );
	}

	/**
	 * PHP 8.6 deprecates a class constant called "namespace" (any case), so the shipped code
	 * must not declare one. The tokenizer sees it on every PHP version, so this runs on 8.2 too.
	 */
	public function test_no_shipped_file_declares_a_class_constant_called_namespace(): void {
		$files = array( self::ROOT . '/liddie-for-woocommerce.php', self::ROOT . '/uninstall.php' );
		foreach ( array( '/src', '/lib' ) as $dir ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === strtolower( $file->getExtension() ) ) {
					$files[] = $file->getPathname();
				}
			}
		}
		$offenders = array();
		foreach ( $files as $path ) {
			$tokens      = token_get_all( (string) file_get_contents( $path ) );
			$after_const = false;
			foreach ( $tokens as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				if ( $after_const && is_array( $token ) && 'namespace' === strtolower( $token[1] ) ) {
					$offenders[] = str_replace( '\\', '/', $path ) . ':' . $token[2];
				}
				$after_const = is_array( $token ) && T_CONST === $token[0];
			}
		}
		self::assertSame( array(), $offenders, 'Rename the constant: PHP 8.6 deprecates a class constant called namespace.' );
	}
}
