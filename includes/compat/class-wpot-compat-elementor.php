<?php
/**
 * Elementor compatibility bridge.
 *
 * Known limitation: Elementor stores page content in the _elementor_data post
 * meta, not in post_content, so the full per-language content versions
 * (Content_Store + the_posts swap) do not apply to Elementor-built pages.
 * The string-based model was removed — nothing here records or rewrites
 * widget strings anymore.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Compat;

/**
 * Elementor compat class — kept as a loading stub for future work.
 */
class Elementor
{

    /**
     * Constructor.
     */
    public function __construct()
    {
        // No hooks — see file docblock.
    }
}
