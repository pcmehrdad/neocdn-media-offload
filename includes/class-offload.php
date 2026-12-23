<?php
/**
 * Media offload + URL rewriting.
 *
 * @package NeoCDN_Media_Offload
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offload orchestration.
 */
class NeoCDN_Media_Offload {

	const META_OFFLOADED = '_neocdn_offloaded';
	const META_KEYS      = '_neocdn_keys';
	const META_ERROR     = '_neocdn_error';

	/**
	 * Settings service.
	 *
	 * @var NeoCDN_Media_Offload_Settings
	 */
	private $settings;

	/**
	 * S3 client service.
	 *
	 * @var NeoCDN_Media_Offload_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param NeoCDN_Media_Offload_Settings $settings Settings.
	 * @param NeoCDN_Media_Offload_Client   $client Client.
	 */
	public function __construct( NeoCDN_Media_Offload_Settings $settings, NeoCDN_Media_Offload_Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		// After EWWW (priority 15) so WebP companions exist before we PUT / optionally delete local.
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_metadata' ), 100, 2 );
		add_action( 'ewww_image_optimizer_after_optimize_attachment', array( $this, 'on_ewww_after_optimize' ), 20, 2 );
		add_action( 'delete_attachment', array( $this, 'on_delete' ), 10, 1 );

		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 20, 2 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_srcset' ), 20, 5 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'filter_image_src' ), 20, 4 );

		// post_content stores literal URLs (often a CDN base baked in at authoring time);
		// normalize them to the active cdn_base at output. Late priority: after
		// wp_filter_content_tags and shortcode/block rendering.
		add_filter( 'the_content', array( $this, 'filter_content_urls' ), 999 );
		add_filter( 'the_excerpt', array( $this, 'filter_content_urls' ), 999 );
		add_filter( 'post_thumbnail_html', array( $this, 'filter_content_urls' ), 999 );
		add_filter( 'widget_block_content', array( $this, 'filter_content_urls' ), 999 );

		// With remove_local, disk is empty so core wp_unique_filename would reuse names and overwrite CDN keys.
		add_filter( 'pre_wp_unique_filename_file_list', array( $this, 'filter_unique_filename_file_list' ), 10, 3 );
		add_filter( 'wp_unique_filename', array( $this, 'filter_unique_filename' ), 10, 6 );

		// Cover files that skip metadata (e.g. some non-images) via add_attachment.
		add_action( 'add_attachment', array( $this, 'on_add_attachment' ), 20 );
	}

	/**
	 * Offload after attachment is created (non-image / early).
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	public function on_add_attachment( $attachment_id ) {
		if ( ! $this->settings->is_enabled() ) {
			return;
		}
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			return;
		}
		// Images get a second pass in on_metadata with sizes; skip duplicate for images.
		$mime = get_post_mime_type( $attachment_id );
		if ( is_string( $mime ) && strpos( $mime, 'image/' ) === 0 ) {
			return;
		}
		$this->offload_attachment( $attachment_id );
	}

	/**
	 * Merge known offloaded basenames into the uniqueness file list (subsize collision checks).
	 *
	 * Core only scandirs disk; after remove_local that dir looks empty even when Media Library / CDN still hold the name.
	 *
	 * @param array|null $files Files.
	 * @param string     $dir Directory.
	 * @param string     $filename Proposed name.
	 * @return array|null
	 */
	public function filter_unique_filename_file_list( $files, $dir, $filename ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! $this->settings->is_enabled() ) {
			return $files;
		}
		$subdir = $this->uploads_subdir_from_dir( $dir );
		if ( null === $subdir ) {
			return $files;
		}

		$known = $this->known_basenames_in_subdir( $subdir );
		if ( empty( $known ) ) {
			return $files;
		}

		if ( null === $files ) {
			$scanned = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$files   = is_array( $scanned ) ? $scanned : array();
		}
		if ( ! is_array( $files ) ) {
			$files = array();
		}

		return array_values( array_unique( array_merge( $files, $known ) ) );
	}

	/**
	 * Ensure unique names when local files were removed after offload (or already on CDN).
	 *
	 * @param string        $filename Filename.
	 * @param string        $ext Extension including dot.
	 * @param string        $dir Directory.
	 * @param callable|null $callback Callback.
	 * @param string[]      $alt_filenames Alternates.
	 * @param int|string    $number Number used so far.
	 * @return string
	 */
	public function filter_unique_filename( $filename, $ext, $dir, $callback, $alt_filenames, $number ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! $this->settings->is_enabled() ) {
			return $filename;
		}
		$subdir = $this->uploads_subdir_from_dir( $dir );
		if ( null === $subdir ) {
			return $filename;
		}

		$lc_ext = strtolower( (string) $ext );
		// Keep empty string like core — casting to 0 breaks the first "-{$number}{$ext}" / "{$number}{$ext}" replace.
		$number = ( '' === $number || null === $number ) ? '' : (int) $number;
		$i      = 0;

		while ( $i < 10000 && $this->relative_name_is_taken( $subdir . $filename ) ) {
			$new_number = (int) $number + 1;
			if ( '' === "{$number}{$ext}" ) {
				$filename = "{$filename}-{$new_number}";
			} else {
				$filename = str_replace(
					array( "-{$number}{$lc_ext}", "{$number}{$lc_ext}", "-{$number}{$ext}", "{$number}{$ext}" ),
					"-{$new_number}{$lc_ext}",
					$filename
				);
			}
			$number = $new_number;
			++$i;
		}

		return $filename;
	}

	/**
	 * Uploads-relative subdirectory for an absolute uploads path (trailing slash, or empty for basedir).
	 *
	 * @param string $dir Absolute directory.
	 * @return string|null Null if not under uploads.
	 */
	private function uploads_subdir_from_dir( $dir ) {
		$uploads = wp_get_upload_dir();
		$basedir = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );
		$dir     = wp_normalize_path( trailingslashit( $dir ) );
		if ( strpos( $dir, $basedir ) !== 0 ) {
			return null;
		}
		$rel = substr( $dir, strlen( $basedir ) );
		return '' === $rel ? '' : trailingslashit( ltrim( $rel, '/' ) );
	}

	/**
	 * Basenames known for a uploads subdir (DB attachments + their sizes).
	 *
	 * @param string $subdir e.g. "2026/07/".
	 * @return string[]
	 */
	private function known_basenames_in_subdir( $subdir ) {
		global $wpdb;

		$subdir = ltrim( str_replace( '\\', '/', $subdir ), '/' );
		$like   = $wpdb->esc_like( $subdir ) . '%';
		$rows   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- no core API for a LIKE lookup on _wp_attached_file; runs only during uploads.
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$like
			)
		);

		$names = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $rel ) {
				if ( ! is_string( $rel ) || '' === $rel ) {
					continue;
				}
				$rel = ltrim( str_replace( '\\', '/', $rel ), '/' );
				if ( '' !== $subdir && strpos( $rel, $subdir ) !== 0 ) {
					continue;
				}
				$names[] = basename( $rel );
			}
		}

		// Size filenames from attachment metadata in this folder.
		$meta_rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- no core API for a LIKE lookup on _wp_attached_file; runs only during uploads.
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->postmeta} pf ON pf.post_id = pm.post_id AND pf.meta_key = '_wp_attached_file' AND pf.meta_value LIKE %s
				WHERE pm.meta_key = '_wp_attachment_metadata'", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$like
			)
		);
		if ( is_array( $meta_rows ) ) {
			foreach ( $meta_rows as $row ) {
				$meta = maybe_unserialize( $row->meta_value );
				if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
					continue;
				}
				foreach ( $meta['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
						$names[] = basename( $size['file'] );
					}
				}
			}
		}

		return array_values( array_unique( array_filter( $names ) ) );
	}

	/**
	 * Whether a uploads-relative path is already used locally, in Media Library, or on NeoCDN.
	 *
	 * @param string $relative Relative path.
	 * @return bool
	 */
	private function relative_name_is_taken( $relative ) {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		$uploads  = wp_get_upload_dir();
		$abs      = trailingslashit( $uploads['basedir'] ) . $relative;
		if ( file_exists( $abs ) ) {
			return true;
		}

		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- no core API for a LIKE lookup on _wp_attached_file; runs only during uploads.
			$wpdb->prepare(
				"SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$relative
			)
		);
		if ( $found ) {
			return true;
		}

		// Remote: only when configured; ignore unknown (API down) so uploads are not blocked.
		if ( $this->settings->is_configured() ) {
			$exists = $this->client->object_exists( $this->object_key_for_relative( $relative ) );
			if ( true === $exists ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * After WP builds sizes, push everything to NeoCDN.
	 *
	 * @param array $metadata Metadata.
	 * @param int   $attachment_id ID.
	 * @return array
	 */
	public function on_metadata( $metadata, $attachment_id ) {
		if ( ! $this->settings->is_enabled() ) {
			return $metadata;
		}

		/*
		 * Never delete locals while EWWW is active on this pass.
		 * EWWW may still be creating .jpg.webp (background queue returns early at priority 15;
		 * even in "sync" some installs finish WebP after other plugins touch the files).
		 * Final PUT + optional delete happens in on_ewww_after_optimize.
		 */

		$remove = (bool) $this->settings->get( 'remove_local' ) && ! $this->ewww_may_create_companions();
		$this->offload_attachment(
			$attachment_id,
			is_array( $metadata ) ? $metadata : array(),
			array( 'remove_local' => $remove )
		);
		return $metadata;
	}

	/**
	 * Final offload after EWWW (WebP companions ready). Only place we delete locals when EWWW is present.
	 *
	 * @param int   $attachment_id ID.
	 * @param array $metadata Metadata.
	 * @return void
	 */
	public function on_ewww_after_optimize( $attachment_id, $metadata ) {
		if ( ! $this->settings->is_enabled() ) {
			return;
		}
		$this->offload_attachment(
			$attachment_id,
			is_array( $metadata ) ? $metadata : array(),
			array( 'remove_local' => (bool) $this->settings->get( 'remove_local' ) )
		);
	}

	/**
	 * Upload original + sizes (+ WebP/AVIF companions when present).
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $metadata Optional attachment metadata.
	 * @param array $args {
	 *     Optional arguments.
	 *
	 *     @type bool|null $remove_local Override settings remove_local. Null uses setting.
	 * }
	 * @return true|WP_Error True on success or WP_Error on failure.
	 */
	public function offload_attachment( $attachment_id, array $metadata = array(), array $args = array() ) {
		if ( empty( $metadata ) ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			if ( ! is_array( $metadata ) ) {
				$metadata = array();
			}
		}

		$files = $this->collect_local_files( $attachment_id, $metadata );
		if ( empty( $files ) ) {
			// Already offloaded and locals removed (e.g. EWWW after_optimize ran before our metadata hook).
			if ( get_post_meta( $attachment_id, self::META_OFFLOADED, true ) ) {
				return true;
			}
			return new WP_Error( 'neocdn_no_files', __( 'No local files to offload.', 'neocdn-media-offload' ) );
		}

		$uploaded_keys = array();
		foreach ( $files as $abs => $rel ) {
			$key  = $this->object_key_for_relative( $rel );
			$mime = wp_check_filetype( $abs );
			$type = ! empty( $mime['type'] ) ? $mime['type'] : 'application/octet-stream';
			// Companions like .jpg.webp are not in WP mime maps reliably.
			if ( preg_match( '/\.webp$/i', $abs ) ) {
				$type = 'image/webp';
			} elseif ( preg_match( '/\.avif$/i', $abs ) ) {
				$type = 'image/avif';
			}
			$result = $this->client->put_file( $key, $abs, $type );
			if ( is_wp_error( $result ) ) {
				update_post_meta( $attachment_id, self::META_ERROR, $result->get_error_message() );
				return $result;
			}
			$uploaded_keys[] = $key;
		}

		$prev = get_post_meta( $attachment_id, self::META_KEYS, true );
		if ( is_array( $prev ) ) {
			$uploaded_keys = array_values( array_unique( array_merge( $prev, $uploaded_keys ) ) );
		}

		update_post_meta( $attachment_id, self::META_OFFLOADED, 1 );
		update_post_meta( $attachment_id, self::META_KEYS, $uploaded_keys );
		delete_post_meta( $attachment_id, self::META_ERROR );

		$remove = array_key_exists( 'remove_local', $args )
			? (bool) $args['remove_local']
			: (bool) $this->settings->get( 'remove_local' );
		if ( $remove ) {
			$this->remove_local_files( array_keys( $files ) );
		}

		return true;
	}

	/**
	 * Whether EWWW is present (may create .webp companions).
	 *
	 * Do not use has_action( after_optimize ) — we register that hook ourselves.
	 *
	 * @return bool
	 */
	private function ewww_may_create_companions() {
		return defined( 'EWWW_IMAGE_OPTIMIZER_VERSION' )
			|| class_exists( 'EWWW\Plugin', false )
			|| function_exists( 'ewww_image_optimizer' )
			|| function_exists( 'ewww_image_optimizer_resize_from_meta_data' );
	}

	/**
	 * Delete remote objects when attachment is removed.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	public function on_delete( $attachment_id ) {
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		$keys = get_post_meta( $attachment_id, self::META_KEYS, true );
		if ( ! is_array( $keys ) || empty( $keys ) ) {
			// Best-effort from local path even if never marked.
			$file = get_attached_file( $attachment_id );
			if ( $file ) {
				$rel = $this->relative_uploads_path( $file );
				if ( $rel ) {
					$keys = array( $this->object_key_for_relative( $rel ) );
					$meta = wp_get_attachment_metadata( $attachment_id );
					if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && ! empty( $meta['file'] ) ) {
						$base = trailingslashit( dirname( $meta['file'] ) );
						foreach ( $meta['sizes'] as $size ) {
							if ( empty( $size['file'] ) ) {
								continue;
							}
							$keys[] = $this->object_key_for_relative( $base . $size['file'] );
						}
					}
				}
			}
		}
		if ( ! is_array( $keys ) ) {
			return;
		}
		// Also drop EWWW companions even if an older offload never recorded them in META_KEYS.
		$expanded = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			$expanded[] = $key;
			foreach ( $this->companion_suffixes() as $suffix ) {
				if ( ! str_ends_with( $key, $suffix ) ) {
					$expanded[] = $key . $suffix;
				}
			}
		}
		foreach ( array_unique( $expanded ) as $key ) {
			$this->client->delete_object( $key );
		}
	}

	/**
	 * Rewrite attachment URL to CDN.
	 *
	 * @param string $url URL.
	 * @param int    $attachment_id ID.
	 * @return string
	 */
	public function filter_attachment_url( $url, $attachment_id ) {
		if ( ! $this->should_rewrite( $attachment_id ) ) {
			return $url;
		}
		$rel = $this->attachment_relative_path( $attachment_id );
		if ( ! $rel ) {
			return $url;
		}
		return $this->cdn_url_for_relative( $rel );
	}

	/**
	 * Rewrite image src array.
	 *
	 * @param array|false  $image Image.
	 * @param int          $attachment_id ID.
	 * @param string|int[] $size Size.
	 * @param bool         $icon Icon.
	 * @return array|false
	 */
	public function filter_image_src( $image, $attachment_id, $size, $icon ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! is_array( $image ) || empty( $image[0] ) ) {
			return $image;
		}
		if ( ! $this->should_rewrite( $attachment_id ) ) {
			return $image;
		}
		$mapped = $this->map_local_url_to_cdn( $image[0] );
		if ( $mapped ) {
			$image[0] = $mapped;
		}
		return $image;
	}

	/**
	 * Rewrite srcset URLs.
	 *
	 * @param array  $sources Sources.
	 * @param array  $size_array Size.
	 * @param string $image_src Src.
	 * @param array  $image_meta Meta.
	 * @param int    $attachment_id ID.
	 * @return array
	 */
	public function filter_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! is_array( $sources ) || ! $this->should_rewrite( $attachment_id ) ) {
			return $sources;
		}
		foreach ( $sources as $w => $source ) {
			if ( empty( $source['url'] ) ) {
				continue;
			}
			$mapped = $this->map_local_url_to_cdn( $source['url'] );
			if ( $mapped ) {
				$sources[ $w ]['url'] = $mapped;
			}
		}
		return $sources;
	}

	/**
	 * Rewrite media base URLs embedded in rendered HTML to the active CDN base.
	 *
	 * URLs in post_content are stored literally, so a body authored while one
	 * CDN base was active keeps that base for every visitor. Swap any known
	 * alternate base (e.g. a geo counterpart) for the base active on this
	 * request. Plain string replace also covers srcset attributes.
	 *
	 * @param string $content Rendered HTML.
	 * @return string
	 */
	public function filter_content_urls( $content ) {
		if ( ! is_string( $content ) || '' === $content || ! $this->settings->has_cdn_base() ) {
			return $content;
		}
		if ( ! $this->settings->is_enabled() && ! $this->settings->rewrite_all_attachments() ) {
			return $content;
		}

		$active = (string) $this->settings->get( 'cdn_base' );
		$bases  = $this->alternate_media_bases();

		// Local uploads URLs. Content stores whatever host was active at authoring
		// time (usually the primary host), while wp_get_upload_dir() reflects the
		// per-request host — so match the uploads path on every known host, not
		// just the current one.
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['baseurl'] ) ) {
			$bases[] = trailingslashit( $uploads['baseurl'] );
			$path    = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
			if ( '' !== $path ) {
				foreach ( $this->known_media_hosts() as $host ) {
					$bases[] = trailingslashit( 'https://' . $host . $path );
				}
			}
		}

		/**
		 * Filter the base URLs replaced with the active CDN base in rendered content.
		 *
		 * @param string[] $bases Base URLs (trailing slash).
		 * @param string   $active Active CDN base.
		 */
		$bases = apply_filters( 'neocdn_media_offload_content_url_bases', $bases, $active );

		$bases = array_values(
			array_unique(
				array_filter(
					(array) $bases,
					static function ( $base ) use ( $active ) {
						return is_string( $base ) && '' !== $base && '/' !== $base && $base !== $active;
					}
				)
			)
		);
		if ( empty( $bases ) ) {
			return $content;
		}

		return str_replace( $bases, $active, $content );
	}

	/**
	 * Alternate media CDN base URLs that may appear baked into stored content.
	 *
	 * Sources (behavior identical to the pre-2.0 private constants):
	 * - `NEOCDN_ALT_CDN_BASES` constant in wp-config.php: comma-separated list
	 *   of base URLs, e.g. `https://cdn.example.com/myfiles/,https://ir.example.com/myfiles/`.
	 * - `neocdn_media_offload_alternate_bases` filter to add/replace programmatically.
	 *
	 * @return string[]
	 */
	private function alternate_media_bases() {
		$bases = array();

		if ( defined( 'NEOCDN_ALT_CDN_BASES' ) ) {
			$raw = (string) constant( 'NEOCDN_ALT_CDN_BASES' );
			foreach ( explode( ',', $raw ) as $base ) {
				$base = trim( $base );
				if ( '' !== $base ) {
					$bases[] = trailingslashit( $base );
				}
			}
		}

		/**
		 * Filter alternate media base URLs rewritten to the active CDN base.
		 *
		 * @param string[] $bases Alternate base URLs (trailing slash, no scheme-agnostic forms).
		 */
		$bases = apply_filters( 'neocdn_media_offload_alternate_bases', $bases );

		return is_array( $bases ) ? $bases : array();
	}

	/**
	 * Hostnames whose uploads URLs may appear baked into stored content.
	 *
	 * Sources:
	 * - `NEOCDN_KNOWN_MEDIA_HOSTS` constant in wp-config.php: comma-separated list.
	 * - `neocdn_media_offload_known_media_hosts` filter to add/replace programmatically.
	 *
	 * @return string[]
	 */
	private function known_media_hosts() {
		$hosts = array();

		if ( defined( 'NEOCDN_KNOWN_MEDIA_HOSTS' ) ) {
			$raw = (string) constant( 'NEOCDN_KNOWN_MEDIA_HOSTS' );
			foreach ( explode( ',', $raw ) as $host ) {
				$host = trim( $host );
				if ( '' !== $host ) {
					$hosts[] = $host;
				}
			}
		}

		/**
		 * Filter hostnames matched when rewriting stored uploads URLs.
		 *
		 * @param string[] $hosts Hostnames, e.g. array( 'www.example.com', 'ir.example.com' ).
		 */
		$hosts = apply_filters( 'neocdn_media_offload_known_media_hosts', $hosts );

		return is_array( $hosts ) ? $hosts : array();
	}

	/**
	 * Whether URLs should point at CDN.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	private function should_rewrite( $attachment_id ) {
		if ( ! $this->settings->has_cdn_base() ) {
			return false;
		}
		// Manual / bulk migrate: rewrite everything, do not require _neocdn_offloaded.
		if ( $this->settings->rewrite_all_attachments() ) {
			return true;
		}
		// Default: only items this plugin has offloaded.
		if ( ! $this->settings->is_enabled() ) {
			return false;
		}
		return (bool) get_post_meta( $attachment_id, self::META_OFFLOADED, true );
	}

	/**
	 * Uploads-relative path for an attachment (from disk path or _wp_attached_file).
	 *
	 * @param int $attachment_id ID.
	 * @return string|null
	 */
	private function attachment_relative_path( $attachment_id ) {
		$file = get_attached_file( $attachment_id, true );
		if ( $file ) {
			$rel = $this->relative_uploads_path( $file );
			if ( $rel ) {
				return $rel;
			}
		}
		$meta = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( is_string( $meta ) && '' !== $meta ) {
			return ltrim( str_replace( '\\', '/', $meta ), '/' );
		}
		return null;
	}

	/**
	 * Collect abs path => relative uploads path (original, sizes, WebP/AVIF companions).
	 *
	 * @param int   $attachment_id ID.
	 * @param array $metadata Meta.
	 * @return array<string,string>
	 */
	private function collect_local_files( $attachment_id, array $metadata ) {
		$out  = array();
		$file = get_attached_file( $attachment_id );
		if ( $file && file_exists( $file ) ) {
			$rel = $this->relative_uploads_path( $file );
			if ( $rel ) {
				$out[ $file ] = $rel;
			}
		}

		$uploads = wp_get_upload_dir();
		$basedir = trailingslashit( $uploads['basedir'] );

		if ( ! empty( $metadata['file'] ) ) {
			$main_rel = ltrim( str_replace( '\\', '/', $metadata['file'] ), '/' );
			$main_abs = $basedir . $main_rel;
			if ( file_exists( $main_abs ) ) {
				$out[ $main_abs ] = $main_rel;
			}
			$dir = trailingslashit( dirname( $main_rel ) );
			if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				foreach ( $metadata['sizes'] as $size ) {
					if ( empty( $size['file'] ) ) {
						continue;
					}
					$rel = $dir . $size['file'];
					$abs = $basedir . $rel;
					if ( file_exists( $abs ) ) {
						$out[ $abs ] = $rel;
					}
				}
			}
		}

		// EWWW-style companions: sample.jpg.webp next to sample.jpg (not listed in attachment metadata).
		foreach ( array_keys( $out ) as $abs ) {
			foreach ( $this->companion_suffixes() as $suffix ) {
				$companion = $abs . $suffix;
				if ( ! file_exists( $companion ) ) {
					continue;
				}
				$rel = $this->relative_uploads_path( $companion );
				if ( $rel ) {
					$out[ $companion ] = $rel;
				}
			}
		}

		return $out;
	}

	/**
	 * Suffixes appended to originals for optimizer companions (EWWW WebP, etc.).
	 *
	 * @return string[]
	 */
	private function companion_suffixes() {
		/**
		 * Filter companion filename suffixes to offload alongside Media Library files.
		 *
		 * @param string[] $suffixes e.g. array( '.webp', '.avif' ).
		 */
		$suffixes = apply_filters( 'neocdn_media_offload_companion_suffixes', array( '.webp', '.avif' ) );
		return is_array( $suffixes ) ? $suffixes : array( '.webp', '.avif' );
	}

	/**
	 * Path relative to uploads basedir.
	 *
	 * @param string $abs Absolute path.
	 * @return string|null
	 */
	private function relative_uploads_path( $abs ) {
		$uploads = wp_get_upload_dir();
		$base    = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );
		$abs     = wp_normalize_path( $abs );
		if ( strpos( $abs, $base ) !== 0 ) {
			return null;
		}
		return ltrim( substr( $abs, strlen( $base ) ), '/' );
	}

	/**
	 * S3 object key for a uploads-relative path.
	 *
	 * @param string $relative Relative.
	 * @return string
	 */
	public function object_key_for_relative( $relative ) {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		return $this->settings->get( 'object_prefix' ) . $relative;
	}

	/**
	 * Public CDN URL for uploads-relative path.
	 *
	 * @param string $relative Relative.
	 * @return string
	 */
	public function cdn_url_for_relative( $relative ) {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		return $this->settings->get( 'cdn_base' ) . $relative;
	}

	/**
	 * Map a local media URL to CDN if under uploads.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	private function map_local_url_to_cdn( $url ) {
		$uploads = wp_get_upload_dir();
		$baseurl = trailingslashit( $uploads['baseurl'] );
		if ( strpos( $url, $baseurl ) === 0 ) {
			$rel = substr( $url, strlen( $baseurl ) );
			return $this->cdn_url_for_relative( $rel );
		}
		// Already CDN?
		$cdn = $this->settings->get( 'cdn_base' );
		if ( $cdn && strpos( $url, $cdn ) === 0 ) {
			return $url;
		}
		return null;
	}

	/**
	 * Unlink local files after successful offload.
	 *
	 * @param string[] $files Absolute paths.
	 * @return void
	 */
	private function remove_local_files( array $files ) {
		foreach ( $files as $file ) {
			if ( is_string( $file ) && file_exists( $file ) && wp_is_writable( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}
}
