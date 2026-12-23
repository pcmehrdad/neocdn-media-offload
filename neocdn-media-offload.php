<?php
/**
 * Plugin Name:       NeoCDN Media Offload
 * Plugin URI:        https://github.com/pcmehrdad/neocdn-media-offload
 * Description:       Offload WordPress media uploads to NeoCDN (S3-compatible API) and serve them from your CDN URL.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.2
 * Author:            NeoCDN
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Update URI:        https://github.com/pcmehrdad/neocdn-media-offload
 * Text Domain:       neocdn-media-offload
 * Domain Path:       /languages
 *
 * @package NeoCDN_Media_Offload
 */

defined( 'ABSPATH' ) || exit;

define( 'NEOCDN_MEDIA_OFFLOAD_VERSION', '1.0.0' );
define( 'NEOCDN_MEDIA_OFFLOAD_FILE', __FILE__ );
define( 'NEOCDN_MEDIA_OFFLOAD_DIR', plugin_dir_path( __FILE__ ) );
define( 'NEOCDN_MEDIA_OFFLOAD_URL', plugin_dir_url( __FILE__ ) );

require_once NEOCDN_MEDIA_OFFLOAD_DIR . 'includes/class-settings.php';
require_once NEOCDN_MEDIA_OFFLOAD_DIR . 'includes/class-client.php';
require_once NEOCDN_MEDIA_OFFLOAD_DIR . 'includes/class-offload.php';
require_once NEOCDN_MEDIA_OFFLOAD_DIR . 'includes/class-admin.php';
require_once NEOCDN_MEDIA_OFFLOAD_DIR . 'includes/class-updater.php';

/**
 * Boot the plugin.
 *
 * @return void
 */
function neocdn_media_offload_bootstrap() {
	$settings = NeoCDN_Media_Offload_Settings::instance();
	$client   = new NeoCDN_Media_Offload_Client( $settings );
	$offload  = new NeoCDN_Media_Offload( $settings, $client );
	$offload->hooks();

	if ( is_admin() ) {
		$admin = new NeoCDN_Media_Offload_Admin( $settings, $client, $offload );
		$admin->hooks();
		NeoCDN_Media_Offload_Updater::boot( NEOCDN_MEDIA_OFFLOAD_FILE );
	}
}
add_action( 'plugins_loaded', 'neocdn_media_offload_bootstrap' );

/**
 * Load bundled translations (the plugin is not hosted on WordPress.org).
 *
 * @return void
 */
function neocdn_media_offload_load_textdomain() {
	load_plugin_textdomain( 'neocdn-media-offload', false, dirname( plugin_basename( NEOCDN_MEDIA_OFFLOAD_FILE ) ) . '/languages' );
}
add_action( 'init', 'neocdn_media_offload_load_textdomain' );
