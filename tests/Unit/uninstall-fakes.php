<?php
/**
 * Fakes that only the uninstall test needs: a recording wpdb and Action Scheduler.
 * Loaded in a separate PHP process, so they never leak into the other unit tests.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

// phpcs:disable

/** Records every statement instead of touching a database. */
class wpdb {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';
	/** @var list<string> */
	public array $queries = array();
	public function prepare( string $query, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[is]/',
			static function ( array $m ) use ( &$i, $args ): string {
				$value = (string) $args[ $i++ ];
				return '%i' === $m[0] ? '`' . $value . '`' : "'" . $value . "'";
			},
			$query
		);
	}
	public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
	public function query( string $query ): int {
		$this->queries[] = $query;
		return 0;
	}
}

/** @var list<string> Hooks unscheduled. */
$GLOBALS['liddie_unscheduled'] = array();
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
	$GLOBALS['liddie_unscheduled'][] = $hook . '@' . $group;
}
