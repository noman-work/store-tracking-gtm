<?php
/**
 * Removes the saved GA4 ID and the "purchase already tracked" order flag.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function stg_uninstall_site() {
	global $wpdb;

	delete_option( 'stg_ga4_id' );

	// Classic order storage.
	delete_metadata( 'post', 0, '_stg_tracked', '', true );

	// High-Performance Order Storage.
	$table = $wpdb->prefix . 'wc_orders_meta';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
		$wpdb->delete( $table, array( 'meta_key' => '_stg_tracked' ) );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $stg_site_id ) {
		switch_to_blog( $stg_site_id );
		stg_uninstall_site();
		restore_current_blog();
	}
} else {
	stg_uninstall_site();
}
