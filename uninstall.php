<?php
/**
 * Removes plugin data, only when the site owner opted in.
 *
 * @package Liberonda\Translate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/class-install.php';

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $liberonda_translate_site ) {
		switch_to_blog( $liberonda_translate_site );
		Liberonda\Translate\Install::uninstall();
		restore_current_blog();
	}
} else {
	Liberonda\Translate\Install::uninstall();
}
