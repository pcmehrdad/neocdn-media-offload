<?php
/**
 * Admin settings UI + Media Library NeoCDN column.
 *
 * @package NeoCDN_Media_Offload
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings screen under Media.
 */
class NeoCDN_Media_Offload_Admin {

	const PAGE_SLUG    = 'neocdn-media-offload';
	const FLASH_PREFIX = 'neocdn_media_offload_notice_';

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
	 * Offload service.
	 *
	 * @var NeoCDN_Media_Offload
	 */
	private $offload;

	/**
	 * Constructor.
	 *
	 * @param NeoCDN_Media_Offload_Settings $settings Settings.
	 * @param NeoCDN_Media_Offload_Client   $client Client.
	 * @param NeoCDN_Media_Offload          $offload Offload.
	 */
	public function __construct( NeoCDN_Media_Offload_Settings $settings, NeoCDN_Media_Offload_Client $client, NeoCDN_Media_Offload $offload ) {
		$this->settings = $settings;
		$this->client   = $client;
		$this->offload  = $offload;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'handle_post' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_notices', array( $this, 'failed_offload_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( NEOCDN_MEDIA_OFFLOAD_FILE ), array( $this, 'action_links' ) );

		add_filter( 'manage_media_columns', array( $this, 'media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'media_column_content' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this, 'media_row_actions' ), 10, 2 );
		add_action( 'admin_post_neocdn_retry_offload', array( $this, 'handle_retry' ) );
	}

	/**
	 * Settings link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		$url = admin_url( 'upload.php?page=' . self::PAGE_SLUG );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'neocdn-media-offload' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Add menu.
	 *
	 * @return void
	 */
	public function menu() {
		add_media_page(
			__( 'NeoCDN Media Offload', 'neocdn-media-offload' ),
			__( 'NeoCDN Media Offload', 'neocdn-media-offload' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Media list column.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public function media_column( $cols ) {
		$cols['neocdn'] = __( 'NeoCDN', 'neocdn-media-offload' );
		return $cols;
	}

	/**
	 * Column content.
	 *
	 * @param string $col Column.
	 * @param int    $post_id ID.
	 * @return void
	 */
	public function media_column_content( $col, $post_id ) {
		if ( 'neocdn' !== $col ) {
			return;
		}
		$off = (bool) get_post_meta( $post_id, NeoCDN_Media_Offload::META_OFFLOADED, true );
		$err = (string) get_post_meta( $post_id, NeoCDN_Media_Offload::META_ERROR, true );
		if ( $off ) {
			echo '<span style="color:#007017;">' . esc_html__( 'Offloaded', 'neocdn-media-offload' ) . '</span>';
			return;
		}
		if ( '' !== $err ) {
			echo '<span style="color:#b32d2e;" title="' . esc_attr( $err ) . '">' . esc_html__( 'Error', 'neocdn-media-offload' ) . '</span>';
			echo '<br /><small>' . esc_html( wp_html_excerpt( $err, 80, '…' ) ) . '</small>';
			return;
		}
		echo '<span style="color:#646970;">' . esc_html__( 'Local', 'neocdn-media-offload' ) . '</span>';
	}

	/**
	 * Row action: Retry offload.
	 *
	 * @param array   $actions Actions.
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public function media_row_actions( $actions, $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		$off = (bool) get_post_meta( $post->ID, NeoCDN_Media_Offload::META_OFFLOADED, true );
		$err = (string) get_post_meta( $post->ID, NeoCDN_Media_Offload::META_ERROR, true );
		if ( $off && '' === $err ) {
			return $actions;
		}
		$url                     = wp_nonce_url(
			admin_url( 'admin-post.php?action=neocdn_retry_offload&attachment_id=' . (int) $post->ID ),
			'neocdn_retry_' . (int) $post->ID
		);
		$actions['neocdn_retry'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Retry NeoCDN offload', 'neocdn-media-offload' ) . '</a>';
		return $actions;
	}

	/**
	 * Retry handler.
	 *
	 * @return void
	 */
	public function handle_retry() {
		$id = isset( $_GET['attachment_id'] ) ? absint( $_GET['attachment_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer() below.
		check_admin_referer( 'neocdn_retry_' . $id );
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to offload this item.', 'neocdn-media-offload' ), 403 );
		}
		$result = $this->offload->offload_attachment( $id );
		$this->flash( is_wp_error( $result ) ? 'retry_fail' : 'retry_ok', is_wp_error( $result ) ? $result->get_error_message() : '' );
		wp_safe_redirect( admin_url( 'upload.php' ) );
		exit;
	}

	/**
	 * Save / test actions.
	 *
	 * @return void
	 */
	public function handle_post() {
		if ( ! isset( $_POST['neocdn_offload_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'neocdn_media_offload_save' );

		$action = sanitize_key( wp_unslash( $_POST['neocdn_offload_action'] ) );

		if ( 'save' === $action || 'save_test' === $action ) {
			$data = array(
				'enabled'       => isset( $_POST['enabled'] ) ? 1 : 0,
				'rewrite_all'   => isset( $_POST['rewrite_all'] ) ? 1 : 0,
				'endpoint'      => isset( $_POST['endpoint'] ) ? esc_url_raw( wp_unslash( $_POST['endpoint'] ) ) : '',
				'region'        => isset( $_POST['region'] ) ? sanitize_text_field( wp_unslash( $_POST['region'] ) ) : 'us-east-1',
				'bucket'        => isset( $_POST['bucket'] ) ? sanitize_text_field( wp_unslash( $_POST['bucket'] ) ) : '',
				'access_key'    => isset( $_POST['access_key'] ) ? sanitize_text_field( wp_unslash( $_POST['access_key'] ) ) : '',
				'secret_key'    => isset( $_POST['secret_key'] ) ? trim( (string) wp_unslash( $_POST['secret_key'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- opaque credential; sanitizing would corrupt it. Never output.
				'cdn_base'      => isset( $_POST['cdn_base'] ) ? esc_url_raw( wp_unslash( $_POST['cdn_base'] ) ) : '',
				'object_prefix' => isset( $_POST['object_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['object_prefix'] ) ) : '',
				'remove_local'  => isset( $_POST['remove_local'] ) ? 1 : 0,
				'path_style'    => 1,
			);
			$this->settings->update( $data );

			if ( 'save' === $action ) {
				$this->flash( 'saved' );
				wp_safe_redirect( admin_url( 'upload.php?page=' . self::PAGE_SLUG ) );
				exit;
			}
		}

		if ( 'save_test' === $action || 'test' === $action ) {
			$result = $this->client->head_bucket();
			$this->flash( is_wp_error( $result ) ? 'test_fail' : 'test_ok', is_wp_error( $result ) ? $result->get_error_message() : '' );
			wp_safe_redirect( admin_url( 'upload.php?page=' . self::PAGE_SLUG ) );
			exit;
		}
	}

	/**
	 * Queue a one-shot admin notice for the current user.
	 *
	 * Stored server-side so notice text can never be injected through a crafted URL.
	 *
	 * @param string $code   Notice code.
	 * @param string $detail Optional error detail.
	 * @return void
	 */
	private function flash( $code, $detail = '' ) {
		set_transient(
			self::FLASH_PREFIX . get_current_user_id(),
			array(
				'code'   => $code,
				'detail' => (string) $detail,
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Flash notices.
	 *
	 * @return void
	 */
	public function notices() {
		$key   = self::FLASH_PREFIX . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) || empty( $flash['code'] ) ) {
			return;
		}
		delete_transient( $key );
		$msg = (string) $flash['code'];
		$err = isset( $flash['detail'] ) ? (string) $flash['detail'] : '';

		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'neocdn-media-offload' ) . '</p></div>';
		} elseif ( 'test_ok' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Connection OK — NeoCDN answered HeadBucket.', 'neocdn-media-offload' ) . '</p></div>';
		} elseif ( 'test_fail' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Connection failed:', 'neocdn-media-offload' ) . ' ' . esc_html( $err ) . '</p></div>';
		} elseif ( 'retry_ok' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'NeoCDN offload retry succeeded.', 'neocdn-media-offload' ) . '</p></div>';
		} elseif ( 'retry_fail' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'NeoCDN offload retry failed:', 'neocdn-media-offload' ) . ' ' . esc_html( $err ) . '</p></div>';
		}
	}

	/**
	 * Global notice when recent attachments failed offload.
	 *
	 * @return void
	 */
	public function failed_offload_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'upload', 'media', 'attachment' ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$q = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => NeoCDN_Media_Offload::META_ERROR,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		if ( ! $q->have_posts() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Some media failed NeoCDN offload — check the NeoCDN column and use “Retry NeoCDN offload”.', 'neocdn-media-offload' );
		echo ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'Media Library', 'neocdn-media-offload' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s          = $this->settings->all();
		$const_hint = defined( 'NEOCDN_ACCESS_KEY' ) || defined( 'NEOCDN_SECRET_KEY' );
		?>
		<div class="wrap" style="max-width:720px;">
			<h1><?php esc_html_e( 'NeoCDN Media Offload', 'neocdn-media-offload' ); ?></h1>
			<p><?php esc_html_e( 'Send Media Library uploads to NeoCDN’s S3 API and rewrite public URLs to your CDN serve path.', 'neocdn-media-offload' ); ?></p>

			<?php if ( $const_hint ) : ?>
				<div class="notice notice-info"><p>
					<?php esc_html_e( 'Some values are locked by wp-config.php constants (NEOCDN_*).', 'neocdn-media-offload' ); ?>
				</p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'neocdn_media_offload_save' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable offload', 'neocdn-media-offload' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'], 1 ); ?> />
								<?php esc_html_e( 'Upload new media to NeoCDN', 'neocdn-media-offload' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Rewrite all media URLs', 'neocdn-media-offload' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="rewrite_all" value="1" <?php checked( ! empty( $s['rewrite_all'] ), true ); ?> />
								<?php esc_html_e( 'Serve every attachment from Public CDN base (ignore _neocdn_offloaded)', 'neocdn-media-offload' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Use this after a manual/bulk migrate when all files already live on NeoCDN. Broken images appear if some files are not on the CDN yet. The NeoCDN column still shows which items this plugin itself offloaded.', 'neocdn-media-offload' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_endpoint"><?php esc_html_e( 'S3 API endpoint', 'neocdn-media-offload' ); ?></label></th>
						<td>
							<input name="endpoint" id="neocdn_endpoint" type="url" class="regular-text" value="<?php echo esc_attr( $s['endpoint'] ); ?>" placeholder="http://127.0.0.1:4001" />
							<p class="description"><?php esc_html_e( 'NeoCDN api port, path-style. Production stacks use :4001 (not :4101). WordPress must be able to reach this host — open the firewall for the WP server IP.', 'neocdn-media-offload' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_region"><?php esc_html_e( 'Region', 'neocdn-media-offload' ); ?></label></th>
						<td><input name="region" id="neocdn_region" type="text" class="regular-text" value="<?php echo esc_attr( $s['region'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_bucket"><?php esc_html_e( 'Bucket', 'neocdn-media-offload' ); ?></label></th>
						<td><input name="bucket" id="neocdn_bucket" type="text" class="regular-text" value="<?php echo esc_attr( $s['bucket'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_access"><?php esc_html_e( 'Access key', 'neocdn-media-offload' ); ?></label></th>
						<td><input name="access_key" id="neocdn_access" type="text" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $s['access_key'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_secret"><?php esc_html_e( 'Secret key', 'neocdn-media-offload' ); ?></label></th>
						<td>
							<input name="secret_key" id="neocdn_secret" type="password" class="regular-text" autocomplete="new-password" value="" placeholder="<?php echo $s['secret_key'] ? esc_attr__( '(unchanged)', 'neocdn-media-offload' ) : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Leave blank to keep the current secret. Re-enter before Save &amp; Test if you just set it.', 'neocdn-media-offload' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_cdn"><?php esc_html_e( 'Public CDN base URL', 'neocdn-media-offload' ); ?></label></th>
						<td>
							<input name="cdn_base" id="neocdn_cdn" type="url" class="regular-text" value="<?php echo esc_attr( $s['cdn_base'] ); ?>" placeholder="http://127.0.0.1:4102/myfiles/" />
							<p class="description"><?php esc_html_e( 'Serve URL + route base_path (must end with /). Example: https://cdn.example.com/myfiles/', 'neocdn-media-offload' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="neocdn_prefix"><?php esc_html_e( 'S3 key prefix', 'neocdn-media-offload' ); ?></label></th>
						<td>
							<input name="object_prefix" id="neocdn_prefix" type="text" class="regular-text" value="<?php echo esc_attr( $s['object_prefix'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Default wp-content/uploads/ matches NeoCDN strip_prefixes. Public URLs still use the path after uploads/.', 'neocdn-media-offload' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Remove local files', 'neocdn-media-offload' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="remove_local" value="1" <?php checked( $s['remove_local'], 1 ); ?> />
								<?php esc_html_e( 'Delete files from wp-content/uploads after a successful upload to NeoCDN', 'neocdn-media-offload' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" class="button button-primary" name="neocdn_offload_action" value="save"><?php esc_html_e( 'Save settings', 'neocdn-media-offload' ); ?></button>
					<button type="submit" class="button" name="neocdn_offload_action" value="save_test"><?php esc_html_e( 'Save &amp; Test connection', 'neocdn-media-offload' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Save & Test runs HeadBucket (~12s max). If it spins, the API is usually unreachable from this server (wrong port or firewall DROP).', 'neocdn-media-offload' ); ?></p>
			</form>

			<hr />
			<h2><?php esc_html_e( 'How it maps', 'neocdn-media-offload' ); ?></h2>
			<ol>
				<li><?php esc_html_e( 'WP saves under uploads/2024/07/photo.jpg', 'neocdn-media-offload' ); ?></li>
				<li><?php esc_html_e( 'Plugin PUTs to s3://bucket/wp-content/uploads/2024/07/photo.jpg', 'neocdn-media-offload' ); ?></li>
				<li><?php esc_html_e( 'NeoCDN strips wp-content/uploads/ → stores 2024/07/photo.jpg', 'neocdn-media-offload' ); ?></li>
				<li><?php esc_html_e( 'Public URL becomes {CDN base}2024/07/photo.jpg', 'neocdn-media-offload' ); ?></li>
			</ol>

			<h2><?php esc_html_e( 'wp-config.php (optional)', 'neocdn-media-offload' ); ?></h2>
			<pre style="background:#f6f7f7;padding:12px;overflow:auto;direction:ltr;text-align:left;">define( 'NEOCDN_ENDPOINT', 'http://127.0.0.1:4101' );
define( 'NEOCDN_REGION', 'us-east-1' );
define( 'NEOCDN_BUCKET', 'mybucket' );
define( 'NEOCDN_ACCESS_KEY', 'dev-access' );
define( 'NEOCDN_SECRET_KEY', 'dev-secret-change-me' );
define( 'NEOCDN_CDN_BASE', 'http://127.0.0.1:4102/myfiles/' );</pre>
		</div>
		<?php
	}
}
