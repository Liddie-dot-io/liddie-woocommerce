<?php
/**
 * The plugin compiles without deprecations on every supported PHP, including 8.6.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Webhook\WebhookController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpCompatibilityTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	public function test_the_webhook_route_keeps_its_public_address(): void {
		self::assertSame( 'liddie/v1', WebhookController::REST_NAMESPACE );
		self::assertSame( '/webhook', WebhookController::ROUTE );
	}

	/**
	 * PHP 8.6 deprecates a class constant called "namespace" (any case), so the shipped code
	 * must not declare one, in any declaration form. The tokenizer sees it on every PHP
	 * version, so this runs on 8.2 too.
	 */
	public function test_no_shipped_file_declares_a_class_constant_called_namespace(): void {
		$files = array( self::ROOT . '/liddie-for-woocommerce.php', self::ROOT . '/uninstall.php' );
		foreach ( array( '/src', '/lib', '/bin' ) as $dir ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === strtolower( $file->getExtension() ) ) {
					$files[] = $file->getPathname();
				}
			}
		}
		$offenders = array();
		foreach ( $files as $path ) {
			foreach ( self::namespace_constant_lines( (string) file_get_contents( $path ) ) as $line ) {
				$offenders[] = str_replace( '\\', '/', $path ) . ':' . $line;
			}
		}
		self::assertSame( array(), $offenders, 'Rename the constant: PHP 8.6 deprecates a class constant called namespace.' );
	}

	/**
	 * Every declaration form PHP accepts, each naming a constant "namespace".
	 *
	 * @return array<string, array{0: string, 1: list<int>}>
	 */
	public static function declarations(): array {
		return array(
			'plain'                    => array( "<?php\nclass A {\n\tconst NAMESPACE = 1;\n}", array( 3 ) ),
			'second in a list'         => array( "<?php\nclass A {\n\tconst A = 1, NAMESPACE = 2;\n}", array( 3 ) ),
			'list after an array'      => array( "<?php\nclass A {\n\tconst A = array( 1, 2 ), B = [ 3, [ 4, 5 ] ],\n\t\tnamespace = 6;\n}", array( 4 ) ),
			'typed'                    => array( "<?php\nclass A {\n\tconst string NAMESPACE = 'x';\n}", array( 3 ) ),
			'typed nullable, modifier' => array( "<?php\nclass A {\n\tfinal public const ?string NaMeSpAcE = null;\n}", array( 3 ) ),
			'typed union'              => array( "<?php\nclass A {\n\tconst int|string NAMESPACE = 1;\n}", array( 3 ) ),
			'typed DNF'                => array( "<?php\nclass A {\n\tconst (\\Countable&\\Traversable)|null NAMESPACE = null;\n}", array( 3 ) ),
			'comment before the name'  => array( "<?php\nclass A {\n\tconst /* x */ NAMESPACE /* y */ = 1;\n}", array( 3 ) ),
			'interface, two of them'   => array( "<?php\ninterface I {\n\tconst NAMESPACE = 1;\n\tconst string B = 'b', namespace = 'c';\n}", array( 3, 4 ) ),
			'not a name'               => array( "<?php\nnamespace Foo;\nuse const Bar\\NAMESPACE_X;\nclass A {\n\tconst A = 'namespace', B = self::A, C = \\Foo\\A::NAMESPACE;\n\tconst NAMESPACE_URL = 1;\n\tconst string D = 'namespace';\n}", array() ),
		);
	}

	/**
	 * @param string    $source   PHP source.
	 * @param list<int> $expected Lines of the offending names.
	 */
	#[DataProvider( 'declarations' )]
	public function test_the_scanner_finds_the_name_in_every_declaration_form( string $source, array $expected ): void {
		self::assertSame( $expected, self::namespace_constant_lines( $source ) );
	}

	/**
	 * Lines where a constant called "namespace" (any case) is declared: in "const [type] NAME =
	 * value, NAME = value;" the name is the last token before each top-level "=" and a new name
	 * starts after each top-level "," of the value. "use const" imports are not declarations.
	 *
	 * @param string $source PHP source.
	 * @return list<int>
	 */
	private static function namespace_constant_lines( string $source ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static fn ( array|string $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);
		$lines = array();
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token    = $tokens[ $i ];
			$previous = $tokens[ $i - 1 ] ?? null;
			if ( ! is_array( $token ) || T_CONST !== $token[0] || ( is_array( $previous ) && T_USE === $previous[0] ) ) {
				continue;
			}
			$name     = null;
			$in_value = false;
			$depth    = 0;
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$next = $tokens[ $j ];
				$text = is_array( $next ) ? $next[1] : $next;
				if ( 0 === $depth && ';' === $text ) {
					break;
				}
				if ( ! $in_value ) {
					if ( '=' === $text ) {
						if ( null !== $name && 'namespace' === strtolower( $name[1] ) ) {
							$lines[] = $name[2];
						}
						$in_value = true;
					} elseif ( is_array( $next ) ) {
						$name = $next;
					}
					continue;
				}
				if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
					++$depth;
				} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
					--$depth;
				} elseif ( 0 === $depth && ',' === $text ) {
					$name     = null;
					$in_value = false;
				}
			}
		}
		return $lines;
	}
}
