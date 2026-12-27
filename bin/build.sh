#!/usr/bin/env bash
# Builds dist/opentranslate.zip with the files needed at run time and nothing else.
set -euo pipefail
cd "$(dirname "$0")/.."

header=$(sed -n 's/^ \* Version:[[:space:]]*//p' opentranslate.php)
constant=$(sed -n "s/^define( 'OPENTRANSLATE_VERSION', '\(.*\)' );/\1/p" opentranslate.php)
stable=$(sed -n 's/^Stable tag:[[:space:]]*//p' readme.txt)
if [ -z "$header" ] || [ "$header" != "$constant" ] || [ "$header" != "$stable" ]; then
	echo "Versions differ: header '$header', constant '$constant', stable tag '$stable'." >&2
	exit 1
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/opentranslate" dist
cp -R opentranslate.php uninstall.php readme.txt includes assets languages "$work/opentranslate/"
find "$work/opentranslate" -mindepth 1 -name '.*' -prune -exec rm -rf {} +
chmod -R u=rwX,go=rX "$work/opentranslate"

rm -f dist/opentranslate.zip
( cd "$work" && zip -qrX opentranslate.zip opentranslate )
mv "$work/opentranslate.zip" dist/opentranslate.zip
echo "dist/opentranslate.zip $header"
