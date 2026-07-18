#!/bin/bash

PLUGIN_SLUG="wp-opentranslate"
OUTPUT_DIR="./build"
ZIP_FILE="${OUTPUT_DIR}/${PLUGIN_SLUG}.zip"

mkdir -p "$OUTPUT_DIR"

rm -f "$ZIP_FILE"

echo "Building ${PLUGIN_SLUG} zip bundle..."

zip -r "$ZIP_FILE" . \
    --include \
        "wp-opentranslate.php" \
        "uninstall.php" \
        "readme.txt" \
        "assets/*" \
        "includes/*" \
        "languages/*" \
        "public/*" \
        "templates/*" \
    --exclude "*.git*"

echo "Done! Bundle created at: ${ZIP_FILE}"

