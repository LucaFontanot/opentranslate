<?php
/**
 * Removes plugin data, only when the site owner opted in.
 *
 * @package OpenTranslate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/class-install.php';

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $opentranslate_site ) {
		switch_to_blog( $opentranslate_site );
		OpenTranslate\Install::uninstall();
		restore_current_blog();
	}
} else {
	OpenTranslate\Install::uninstall();
}
