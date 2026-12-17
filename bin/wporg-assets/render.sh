#!/usr/bin/env bash
# Renders the wordpress.org directory assets (.wordpress-org/) with headless Chrome.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
chrome="${CHROME:-/c/Program Files/Google/Chrome/Application/chrome.exe}"
win() { cygpath -w "$1" 2>/dev/null || echo "$1"; }
shot() { # html out width height scale
	"$chrome" --headless=new --disable-gpu --hide-scrollbars --default-background-color=00000000 \
		--force-device-scale-factor="$5" --window-size="$3,$4" \
		--screenshot="$(win "$2")" "file:///$(win "$1" | sed 's#\\#/#g')" >/dev/null 2>&1
}
shot "$here/banner.html" "$root/.wordpress-org/banner-1544x500.png" 1544 500 1
shot "$here/banner.html" "$root/.wordpress-org/banner-772x250.png" 1544 500 0.5
shot "$here/icon.html" "$root/.wordpress-org/icon-256x256.png" 256 256 1
shot "$here/icon.html" "$root/.wordpress-org/icon-128x128.png" 256 256 0.5
echo "Rendered into $root/.wordpress-org"
