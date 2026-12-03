<?php
/**
 * Cancellando il plugin dal pannello si cancellano impostazioni, storico e cache.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'scfs_settings' );
delete_option( 'scfs_history' );
foreach ( array( 1, 7, 30 ) as $giorni ) {
	delete_transient( 'scfs_data_' . $giorni );
}
wp_clear_scheduled_hook( 'scfs_daily_history' );
