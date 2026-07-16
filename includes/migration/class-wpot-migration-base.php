<?php
/**
 * Migration base class.
 *
 * @package WPOpenTranslate
 */

namespace WPOpenTranslate\Migration;

/**
 * Base migration class.
 */
abstract class Migration_Base
{

    /**
     * Dry run mode — preview without saving.
     *
     * @var bool
     */
    protected $dry_run = false;

    /**
     * Results accumulator.
     *
     * @var array
     */
    protected $result = array(
        'languages' => 0,
        'strings' => 0,
        'translations' => 0,
        'slugs' => 0,
        'errors' => 0,
        'message' => '',
    );

    /**
     * Constructor.
     *
     * @param bool $dry_run Preview mode.
     */
    public function __construct($dry_run = false)
    {
        $this->dry_run = $dry_run;
    }

    /**
     * Run the migration.
     *
     * @return array
     */
    abstract public function run();

    /**
     * Get the source plugin name.
     *
     * @return string
     */
    abstract public function get_source_name();

    /**
     * Log a migration step.
     *
     * @param string $message Log message.
     */
    protected function log($message)
    {
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::line($message);
        }
    }

    /**
     * Check if the source plugin tables/data exist.
     *
     * @return bool
     */
    abstract public function source_exists();
}
