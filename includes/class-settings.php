<?php
/**
 * Plugin settings (options + optional wp-config constants).
 *
 * @package NeoCDN_Media_Offload
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings accessor.
 */
class NeoCDN_Media_Offload_Settings {

	const OPTION = 'neocdn_media_offload_settings';

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Cached merged settings.
	 *
	 * @var array<string,mixed>
	 */
	private $cached = null;

	/**
	 * Singleton.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Default option values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'endpoint'      => 'http://127.0.0.1:4101',
			'region'        => 'us-east-1',
			'bucket'        => 'mybucket',
			'access_key'    => '',
			'secret_key'    => '',
			'cdn_base'      => 'http://127.0.0.1:4102/myfiles/',
			'object_prefix' => 'wp-content/uploads/',
			'remove_local'  => 1,
			'path_style'    => 1,
			'enabled'       => 1,
			'rewrite_all'   => 0,
		);
	}

	/**
	 * Merged settings.
	 *
	 * @return array<string,mixed>
	 */
	public function all() {
		if ( null !== $this->cached ) {
			return $this->cached;
		}
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$out = array_merge( self::defaults(), $stored );

		// wp-config.php overrides (for secrets / prod).
		$map = array(
			'NEOCDN_ENDPOINT'      => 'endpoint',
			'NEOCDN_REGION'        => 'region',
			'NEOCDN_BUCKET'        => 'bucket',
			'NEOCDN_ACCESS_KEY'    => 'access_key',
			'NEOCDN_SECRET_KEY'    => 'secret_key',
			'NEOCDN_CDN_BASE'      => 'cdn_base',
			'NEOCDN_OBJECT_PREFIX' => 'object_prefix',
		);
		foreach ( $map as $const => $key ) {
			if ( defined( $const ) ) {
				$out[ $key ] = constant( $const );
			}
		}
		if ( defined( 'NEOCDN_REMOVE_LOCAL' ) ) {
			$out['remove_local'] = constant( 'NEOCDN_REMOVE_LOCAL' ) ? 1 : 0;
		}
		if ( defined( 'NEOCDN_ENABLED' ) ) {
			$out['enabled'] = constant( 'NEOCDN_ENABLED' ) ? 1 : 0;
		}
		if ( defined( 'NEOCDN_REWRITE_ALL' ) ) {
			$out['rewrite_all'] = constant( 'NEOCDN_REWRITE_ALL' ) ? 1 : 0;
		}

		$out['endpoint']      = untrailingslashit( trim( (string) $out['endpoint'] ) );
		$out['cdn_base']      = trailingslashit( trim( (string) $out['cdn_base'] ) );
		$out['object_prefix'] = ltrim( (string) $out['object_prefix'], '/' );
		if ( '' !== $out['object_prefix'] && substr( $out['object_prefix'], -1 ) !== '/' ) {
			$out['object_prefix'] .= '/';
		}
		$out['remove_local'] = empty( $out['remove_local'] ) ? 0 : 1;
		$out['path_style']   = empty( $out['path_style'] ) ? 0 : 1;
		$out['enabled']      = empty( $out['enabled'] ) ? 0 : 1;
		$out['rewrite_all']  = empty( $out['rewrite_all'] ) ? 0 : 1;

		$this->cached = $out;
		return $out;
	}

	/**
	 * Single setting.
	 *
	 * @param string $key Key.
	 * @param mixed  $fallback Value returned when the key is not set.
	 * @return mixed
	 */
	public function get( $key, $fallback = null ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Persist settings (clears cache).
	 *
	 * @param array<string,mixed> $data Data.
	 * @return void
	 */
	public function update( array $data ) {
		$current = get_option( self::OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}
		$merged = array_merge( $current, $data );
		// Do not blank secret if form left it empty.
		if ( isset( $data['secret_key'] ) && '' === $data['secret_key'] && ! empty( $current['secret_key'] ) ) {
			$merged['secret_key'] = $current['secret_key'];
		}
		update_option( self::OPTION, $merged, false );
		$this->cached = null;
	}

	/**
	 * Ready to talk to NeoCDN?
	 *
	 * @return bool
	 */
	public function is_configured() {
		return $this->get( 'endpoint' )
			&& $this->get( 'bucket' )
			&& $this->get( 'access_key' )
			&& $this->get( 'secret_key' )
			&& $this->get( 'cdn_base' )
			&& $this->get( 'region' );
	}

	/**
	 * Offload active?
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return (bool) $this->get( 'enabled' ) && $this->is_configured();
	}

	/**
	 * Public CDN base is set?
	 *
	 * @return bool
	 */
	public function has_cdn_base() {
		$base = (string) $this->get( 'cdn_base' );
		return '' !== $base && '/' !== $base;
	}

	/**
	 * Rewrite every attachment URL to CDN (ignore _neocdn_offloaded).
	 *
	 * @return bool
	 */
	public function rewrite_all_attachments() {
		return (bool) $this->get( 'rewrite_all' ) && $this->has_cdn_base();
	}
}
