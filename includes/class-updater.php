<?php
/**
 * GitHub-release auto-updates via plugin-update-checker (bundled in release zips).
 *
 * @package NeoCDN_Media_Offload
 */

defined( 'ABSPATH' ) || exit;

/**
 * Update-checker bootstrap.
 */
class NeoCDN_Media_Offload_Updater {

	const GITHUB_REPO = 'pcmehrdad/neocdn-media-offload';
	const PUC_FILE    = 'vendor/plugin-update-checker/plugin-update-checker.php';
	const PUC_FACTORY = 'YahnisElsts\\PluginUpdateChecker\\v6\\PucFactory';

	/**
	 * Boot the update checker. No-op when the library is not bundled (e.g. a git checkout).
	 *
	 * @param string $plugin_file Main plugin file path.
	 * @return void
	 */
	public static function boot( $plugin_file ) {
		$puc_file = NEOCDN_MEDIA_OFFLOAD_DIR . self::PUC_FILE;
		if ( ! is_readable( $puc_file ) ) {
			return;
		}
		require_once $puc_file;

		$factory = self::PUC_FACTORY;
		if ( ! class_exists( $factory ) ) {
			return;
		}

		$update_checker = $factory::buildUpdateChecker(
			'https://github.com/' . self::GITHUB_REPO . '/',
			$plugin_file,
			'neocdn-media-offload'
		);

		// Install the zip attached to each GitHub release (it bundles vendor/ and the right folder name).
		$update_checker->getVcsApi()->enableReleaseAssets( '/neocdn-media-offload.*\.zip$/i' );
	}
}
