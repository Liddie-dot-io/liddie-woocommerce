<?php
/**
 * Adds the WordPress annotations to the generated core bundle in lib/liddie-core, after
 * bin/update-core-bundle.sh copied it in. The code is not changed: only comments and the
 * direct-access guard of the autoloader.
 *
 * - autoload.php gets "defined( 'ABSPATH' ) || exit;" (the bundle is only loaded by WordPress).
 * - Every PHP file gets one phpcs:disable line for the sniffs that do not apply to a
 *   platform-neutral library: exception messages are never printed as HTML (the plugin shows
 *   its own translated texts), parse_url() runs on URLs the library itself validates, and the
 *   cURL transport is never used in WordPress (the plugin injects its wp_safe_remote_request()
 *   transport, src/Http/WpTransport.php).
 *
 * manifest.json is updated with the new hashes and records the step under
 * "wordpressAnnotations", so the core's bin/verify-bundle.php keeps passing (run it with
 * ABSPATH defined, see bin/update-core-bundle.sh).
 *
 * Idempotent. Usage: php bin/annotate-bundle.php [lib/liddie-core]
 */

declare(strict_types=1);

// $_SERVER['argv'] rather than the global $argv (as the core's bin/build-bundle.php does): PHP
// 8.6 ships register_argc_argv off, so $argv may be undefined, and the CLI SAPI fills
// $_SERVER['argv'] anyway. Anything that is not a non-empty string falls back to the default.
$cli_args = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? array_values($_SERVER['argv']) : [];
$dir      = isset($cli_args[1]) && is_string($cli_args[1]) && '' !== $cli_args[1] ? $cli_args[1] : dirname(__DIR__) . '/lib/liddie-core';
if (!is_dir($dir)) {
    fwrite(STDERR, "No bundle at $dir\n");
    exit(1);
}

const MARK    = '// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions';
const COMMENT = ' -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.';
const GUARD   = "defined('ABSPATH') || exit;";

$changed  = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file instanceof SplFileInfo || 'php' !== $file->getExtension()) {
        continue;
    }
    $path   = $file->getPathname();
    $source = (string) file_get_contents($path);
    $new    = $source;
    if (!str_contains($new, MARK)) {
        $new = preg_replace('/^declare\(strict_types=1\);\n/m', "declare(strict_types=1);\n\n" . MARK . COMMENT . "\n", $new, 1) ?? $new;
    }
    if ('autoload.php' === basename($path) && dirname($path) === rtrim($dir, '/\\') && !str_contains($new, GUARD)) {
        $new = preg_replace('/^(' . preg_quote(MARK, '/') . '.*\n)/m', "$1\n" . GUARD . "\n", $new, 1) ?? $new;
    }
    if ($new === $source) {
        continue;
    }
    if (!str_contains($new, MARK)) {
        fwrite(STDERR, "No strict_types declaration in $path\n");
        exit(1);
    }
    file_put_contents($path, $new);
    ++$changed;
}
$manifest_path = $dir . '/manifest.json';
$manifest      = json_decode((string) file_get_contents($manifest_path), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
    fwrite(STDERR, "manifest.json is malformed\n");
    exit(1);
}
foreach (array_keys($manifest['files']) as $file) {
    $manifest['files'][$file] = hash('sha256', (string) file_get_contents($dir . '/' . $file));
}
$manifest['wordpressAnnotations'] = 'liddie-for-woocommerce bin/annotate-bundle.php: phpcs:disable comments and the autoloader ABSPATH guard; no code changes';
file_put_contents($manifest_path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "Annotated $changed file(s)\n";
