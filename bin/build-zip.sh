#!/usr/bin/env bash
# Builds the distributable plugin zip (build/liddie-for-woocommerce.zip) from the working
# tree, leaving out everything listed in .distignore (dev tooling, tests, vendor).
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
slug="liddie-for-woocommerce"
out="$root/build"
stage="$out/$slug"

rm -rf "$stage" "$out/$slug.zip"
mkdir -p "$stage"

excludes=()
while IFS= read -r line; do
	line="${line%$'\r'}"
	[ -z "$line" ] && continue
	case "$line" in \#*) continue ;; esac
	excludes+=("--exclude=${line#/}")
done < "$root/.distignore"

tar -C "$root" "${excludes[@]}" --exclude=./build -cf - . | tar -C "$stage" -xf -
if command -v zip >/dev/null 2>&1; then
	(cd "$out" && zip -qr "$slug.zip" "$slug")
else
	py="$(command -v python3 || command -v python)"
	(cd "$out" && "$py" -c 'import shutil, sys; shutil.make_archive(sys.argv[1], "zip", ".", sys.argv[1])' "$slug")
fi
echo "Built $out/$slug.zip"
