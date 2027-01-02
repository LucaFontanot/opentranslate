#!/usr/bin/env bash
# Builds dist/liberonda-translate.zip with the files needed at run time and nothing else.
set -euo pipefail
cd "$(dirname "$0")/.."

header=$(sed -n 's/^ \* Version:[[:space:]]*//p' liberonda-translate.php)
constant=$(sed -n "s/^define( 'LIBERONDA_TRANSLATE_VERSION', '\(.*\)' );/\1/p" liberonda-translate.php)
stable=$(sed -n 's/^Stable tag:[[:space:]]*//p' readme.txt)
if [ -z "$header" ] || [ "$header" != "$constant" ] || [ "$header" != "$stable" ]; then
	echo "Versions differ: header '$header', constant '$constant', stable tag '$stable'." >&2
	exit 1
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/liberonda-translate" dist
cp -R liberonda-translate.php uninstall.php readme.txt includes assets languages "$work/liberonda-translate/"
find "$work/liberonda-translate" -mindepth 1 -name '.*' -prune -exec rm -rf {} +
chmod -R u=rwX,go=rX "$work/liberonda-translate"

rm -f dist/liberonda-translate.zip
( cd "$work" && zip -qrX liberonda-translate.zip liberonda-translate )
mv "$work/liberonda-translate.zip" dist/liberonda-translate.zip
echo "dist/liberonda-translate.zip $header"
