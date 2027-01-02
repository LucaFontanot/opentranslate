#!/usr/bin/env bash
# Checks that a tag such as v1.2.3 can be released, and prints its notes from the changelog in readme.txt.
set -euo pipefail
cd "$(dirname "$0")/.."

tag=${1:?Usage: bin/check-release.sh v1.2.3}
version=$(sed -n 's/^ \* Version:[[:space:]]*//p' liberonda-translate.php)
if [ "$tag" != "v$version" ]; then
	echo "The tag is '$tag', but the plugin has version '$version'." >&2
	exit 1
fi

notes=$(awk -v title="= $version =" '
	/^== / { changelog = ( $0 == "== Changelog ==" ); found = 0; next }
	changelog && /^= / { found = ( $0 == title ); next }
	found
' readme.txt)
if [ -z "${notes//[[:space:]]/}" ]; then
	echo "The changelog in readme.txt has no entry '= $version ='." >&2
	exit 1
fi
printf '%s\n' "$notes"
