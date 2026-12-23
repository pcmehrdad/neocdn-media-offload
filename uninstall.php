<?php
/**
 * Uninstall cleanup for NeoCDN Media Offload.
 *
 * Removes plugin settings and post meta. Objects already stored on NeoCDN are left untouched.
 *
 * @package NeoCDN_Media_Offload
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete this plugin's data for the current site.
 *
 * @return void
 */
function neocdn_media_offload_uninstall_site() {
	global $wpdb;

	delete_option( 'neocdn_media_offload_settings' );

	foreach ( array( '_neocdn_offloaded', '_neocdn_keys', '_neocdn_error' ) as $neocdn_meta_key ) {
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $neocdn_meta_key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.DirectDatabaseQuery -- one-shot uninstall cleanup.
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $neocdn_media_offload_site_id ) {
		switch_to_blog( $neocdn_media_offload_site_id );
		neocdn_media_offload_uninstall_site();
		restore_current_blog();
	}
} else {
	neocdn_media_offload_uninstall_site();
}

wp_cache_flush();
