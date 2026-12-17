#!/usr/bin/env bash
# Rebuilds lib/liddie-core from ../liddie-plugin-core with the WooCommerce scope prefix
# (LiddieWooCommerce\Vendor\). Requires Docker; runs the core's own bundler in php:8.2-cli.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
core="$(cd "$root/../liddie-plugin-core" && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

MSYS_NO_PATHCONV=1 docker run --rm \
	-v "$(cygpath -w "$core" 2>/dev/null || echo "$core"):/core:ro" \
	-v "$(cygpath -w "$tmp" 2>/dev/null || echo "$tmp"):/out" \
	-w /core php:8.2-cli php bin/build-bundle.php woocommerce --out=/out

rm -rf "$root/lib/liddie-core"
mkdir -p "$root/lib"
mv "$tmp/woocommerce/liddie-core" "$root/lib/liddie-core"
MSYS_NO_PATHCONV=1 docker run --rm -v "$(cygpath -w "$root" 2>/dev/null || echo "$root"):/plugin" -w /plugin \
	php:8.2-cli php bin/annotate-bundle.php lib/liddie-core
# The core's verifier, with ABSPATH defined so the guarded autoloader loads.
printf '<?php define("ABSPATH", "/");\n' > "$tmp/abspath.php"
MSYS_NO_PATHCONV=1 docker run --rm \
	-v "$(cygpath -w "$core" 2>/dev/null || echo "$core"):/core:ro" \
	-v "$(cygpath -w "$root" 2>/dev/null || echo "$root"):/plugin:ro" \
	-v "$(cygpath -w "$tmp" 2>/dev/null || echo "$tmp"):/out:ro" \
	-w /core php:8.2-cli php -d auto_prepend_file=/out/abspath.php bin/verify-bundle.php /plugin/lib/liddie-core
echo "Updated lib/liddie-core:"
cat "$root/lib/liddie-core/manifest.json"
