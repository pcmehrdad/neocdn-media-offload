<?php
/**
 * Minimal S3 SigV4 client for NeoCDN (path-style, UNSIGNED-PAYLOAD).
 * Prefer curl so Host matches the signed header (wp_remote_* can rewrite Host).
 *
 * @package NeoCDN_Media_Offload
 */

defined( 'ABSPATH' ) || exit;

/**
 * S3 HTTP client.
 */
class NeoCDN_Media_Offload_Client {

	/**
	 * Settings service.
	 *
	 * @var NeoCDN_Media_Offload_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param NeoCDN_Media_Offload_Settings $settings Settings.
	 */
	public function __construct( NeoCDN_Media_Offload_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Put a local file to S3.
	 *
	 * @param string $key Object key.
	 * @param string $file Absolute path.
	 * @param string $content_type MIME type.
	 * @return true|WP_Error
	 */
	public function put_file( $key, $file, $content_type = 'application/octet-stream' ) {
		if ( ! is_readable( $file ) ) {
			return new WP_Error( 'neocdn_unreadable', __( 'Local file is not readable.', 'neocdn-media-offload' ) );
		}
		$body = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $body ) {
			return new WP_Error( 'neocdn_read_fail', __( 'Failed to read local file.', 'neocdn-media-offload' ) );
		}
		return $this->put_object( $key, $body, $content_type );
	}

	/**
	 * Put object bytes.
	 *
	 * @param string $key Object key.
	 * @param string $body Bytes.
	 * @param string $content_type MIME.
	 * @return true|WP_Error
	 */
	public function put_object( $key, $body, $content_type = 'application/octet-stream' ) {
		$url     = $this->object_url( $key );
		$headers = $this->signed_headers(
			'PUT',
			$url,
			array(
				'Content-Type' => $content_type,
			)
		);
		return $this->request( 'PUT', $url, $headers, $body, array( 200, 201 ), 120, 15 );
	}

	/**
	 * Delete object.
	 *
	 * @param string $key Object key.
	 * @return true|WP_Error
	 */
	public function delete_object( $key ) {
		$url     = $this->object_url( $key );
		$headers = $this->signed_headers( 'DELETE', $url );
		return $this->request( 'DELETE', $url, $headers, null, array( 200, 204, 404 ), 60, 10 );
	}

	/**
	 * Whether an object key exists (S3 HEAD).
	 *
	 * @param string $key Object key.
	 * @return bool|null True/false when known; null on network/config errors.
	 */
	public function object_exists( $key ) {
		if ( ! $this->settings->is_configured() ) {
			return null;
		}
		$url     = $this->object_url( $key );
		$headers = $this->signed_headers( 'HEAD', $url );
		$result  = $this->request( 'HEAD', $url, $headers, null, array( 200 ), 8, 3 );
		if ( true === $result ) {
			return true;
		}
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
				return false;
			}
		}
		return null;
	}

	/**
	 * Head bucket (connection test). Does not fall back to ListBuckets.
	 * Uses a short timeout so Save & Test fails fast if the API is firewalled/unreachable.
	 *
	 * @return true|WP_Error
	 */
	public function head_bucket() {
		$bucket = $this->settings->get( 'bucket' );
		if ( '' === $bucket || '' === $this->settings->get( 'endpoint' ) ) {
			return new WP_Error( 'neocdn_config', __( 'Endpoint and bucket are required.', 'neocdn-media-offload' ) );
		}
		if ( '' === $this->settings->get( 'access_key' ) || '' === $this->settings->get( 'secret_key' ) ) {
			return new WP_Error( 'neocdn_config', __( 'Access key and secret key are required.', 'neocdn-media-offload' ) );
		}
		$url     = $this->endpoint_url() . '/' . rawurlencode( $bucket );
		$headers = $this->signed_headers( 'HEAD', $url );
		// Connect 5s / total 12s — avoids a browser "stuck" state when a host firewall drops :4001.
		return $this->request( 'HEAD', $url, $headers, null, array( 200 ), 12, 5 );
	}

	/**
	 * Build path-style object URL.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public function object_url( $key ) {
		$key    = ltrim( str_replace( '\\', '/', $key ), '/' );
		$bucket = $this->settings->get( 'bucket' );
		$parts  = array_map( 'rawurlencode', explode( '/', $key ) );
		return $this->endpoint_url() . '/' . rawurlencode( $bucket ) . '/' . implode( '/', $parts );
	}

	/**
	 * Endpoint base without trailing slash.
	 *
	 * @return string
	 */
	private function endpoint_url() {
		return untrailingslashit( $this->settings->get( 'endpoint' ) );
	}

	/**
	 * HTTP request preferring curl (Host fidelity).
	 *
	 * @param string               $method Method.
	 * @param string               $url URL.
	 * @param array<string,string> $headers Headers.
	 * @param string|null          $body Body.
	 * @param int[]                $ok_codes OK codes.
	 * @param int                  $timeout Total timeout seconds.
	 * @param int                  $connect_timeout Connect timeout seconds.
	 * @return true|WP_Error
	 */
	private function request( $method, $url, array $headers, $body, array $ok_codes, $timeout = 60, $connect_timeout = 10 ) {
		if ( function_exists( 'curl_init' ) ) {
			return $this->curl_request( $method, $url, $headers, $body, $ok_codes, $timeout, $connect_timeout );
		}
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => $timeout,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		return $this->check_response( wp_remote_request( $url, $args ), $ok_codes );
	}

	/**
	 * Curl request matching online-test Host signing.
	 *
	 * @param string               $method Method.
	 * @param string               $url URL.
	 * @param array<string,string> $headers Headers.
	 * @param string|null          $body Body.
	 * @param int[]                $ok_codes OK codes.
	 * @param int                  $timeout Total timeout.
	 * @param int                  $connect_timeout Connect timeout.
	 * @return true|WP_Error
	 */
	private function curl_request( $method, $url, array $headers, $body, array $ok_codes, $timeout = 60, $connect_timeout = 10 ) {
		$ch = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.
		if ( false === $ch ) {
			return new WP_Error( 'neocdn_curl', __( 'curl_init failed.', 'neocdn-media-offload' ) );
		}

		$hdr_lines = array();
		foreach ( $headers as $k => $v ) {
			$hdr_lines[] = $k . ': ' . $v;
		}

		$opts = array(
			CURLOPT_CUSTOMREQUEST  => strtoupper( $method ),
			CURLOPT_HTTPHEADER     => $hdr_lines,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true,
			CURLOPT_CONNECTTIMEOUT => max( 1, (int) $connect_timeout ),
			CURLOPT_TIMEOUT        => max( 2, (int) $timeout ),
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			// Do not follow redirects — Host/signing would diverge.
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_NOSIGNAL       => true,
		);
		if ( null !== $body ) {
			$opts[ CURLOPT_POSTFIELDS ] = $body;
		}
		// HEAD must not wait for a body.
		if ( strtoupper( $method ) === 'HEAD' ) {
			$opts[ CURLOPT_NOBODY ] = true;
			$opts[ CURLOPT_HEADER ] = true;
		}
		curl_setopt_array( $ch, $opts ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.

		$raw = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.
		if ( false === $raw ) {
			$err   = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.
			$errno = curl_errno( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.
			if ( CURLE_OPERATION_TIMEDOUT === $errno || 28 === $errno ) {
				return new WP_Error(
					'neocdn_timeout',
					sprintf(
						/* translators: %s: endpoint URL */
						__( 'Timed out reaching NeoCDN (%s). Check endpoint port (prod=4001), firewall allowing this WordPress server IP, and that the API is up.', 'neocdn-media-offload' ),
						$url
					)
				);
			}
			return new WP_Error( 'neocdn_curl', $err ? $err : 'curl failed' );
		}
		$code      = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.
		$hsz       = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- curl keeps the signed Host header byte-exact for SigV4.
		$resp_body = is_string( $raw ) ? substr( $raw, $hsz ) : '';

		if ( in_array( $code, $ok_codes, true ) ) {
			return true;
		}
		$msg = sprintf(
			/* translators: 1: HTTP status, 2: body snippet */
			__( 'NeoCDN S3 error HTTP %1$d: %2$s', 'neocdn-media-offload' ),
			$code,
			wp_strip_all_tags( substr( (string) $resp_body, 0, 300 ) )
		);
		return new WP_Error( 'neocdn_s3_http', $msg, array( 'status' => $code ) );
	}

	/**
	 * Sign request headers (UNSIGNED-PAYLOAD).
	 *
	 * @param string               $method HTTP method.
	 * @param string               $url Full URL.
	 * @param array<string,string> $extra Extra headers.
	 * @return array<string,string>
	 */
	private function signed_headers( $method, $url, array $extra = array() ) {
		$region     = $this->settings->get( 'region' );
		$access_key = $this->settings->get( 'access_key' );
		$secret_key = $this->settings->get( 'secret_key' );
		$service    = 's3';

		$parsed = wp_parse_url( $url );
		$host   = isset( $parsed['host'] ) ? $parsed['host'] : '';
		if ( ! empty( $parsed['port'] ) ) {
			$host .= ':' . $parsed['port'];
		}
		$path  = isset( $parsed['path'] ) ? $parsed['path'] : '/';
		$query = isset( $parsed['query'] ) ? $parsed['query'] : '';

		$amz_date   = gmdate( 'Ymd\THis\Z' );
		$date_stamp = gmdate( 'Ymd' );
		$payload    = 'UNSIGNED-PAYLOAD';

		$headers = array_merge(
			array(
				'Host'                 => $host,
				'X-Amz-Content-Sha256' => $payload,
				'X-Amz-Date'           => $amz_date,
			),
			$extra
		);

		$canon = array();
		foreach ( $headers as $k => $v ) {
			$canon[ strtolower( $k ) ] = trim( preg_replace( '/\s+/', ' ', (string) $v ) );
		}
		ksort( $canon );
		$canonical_headers  = '';
		$signed_header_keys = array();
		foreach ( $canon as $k => $v ) {
			$canonical_headers   .= $k . ':' . $v . "\n";
			$signed_header_keys[] = $k;
		}
		$signed_headers = implode( ';', $signed_header_keys );

		$canonical_query   = $this->canonical_query( $query );
		$canonical_request = implode(
			"\n",
			array(
				strtoupper( $method ),
				$path,
				$canonical_query,
				$canonical_headers,
				$signed_headers,
				$payload,
			)
		);

		$credential_scope = $date_stamp . '/' . $region . '/' . $service . '/aws4_request';
		$string_to_sign   = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$amz_date,
				$credential_scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$signing_key = $this->signing_key( $secret_key, $date_stamp, $region, $service );
		$signature   = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$headers['Authorization'] = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$access_key,
			$credential_scope,
			$signed_headers,
			$signature
		);

		return $headers;
	}

	/**
	 * Canonical query string.
	 *
	 * @param string $query Raw query.
	 * @return string
	 */
	private function canonical_query( $query ) {
		if ( '' === $query ) {
			return '';
		}
		$pairs = array();
		parse_str( $query, $parsed ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.parse_str -- input is a parsed URL query.
		ksort( $parsed );
		foreach ( $parsed as $k => $v ) {
			if ( is_array( $v ) ) {
				continue;
			}
			$pairs[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $pairs );
	}

	/**
	 * Derive AWS4 signing key.
	 *
	 * @param string $secret Secret.
	 * @param string $date Date stamp.
	 * @param string $region Region.
	 * @param string $service Service.
	 * @return string Binary key.
	 */
	private function signing_key( $secret, $date, $region, $service ) {
		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}

	/**
	 * Normalize WP HTTP response.
	 *
	 * @param array|WP_Error $response Response.
	 * @param int[]          $ok_codes OK codes.
	 * @return true|WP_Error
	 */
	private function check_response( $response, array $ok_codes ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, $ok_codes, true ) ) {
			return true;
		}
		$body = wp_remote_retrieve_body( $response );
		$msg  = sprintf(
			/* translators: 1: HTTP status, 2: body snippet */
			__( 'NeoCDN S3 error HTTP %1$d: %2$s', 'neocdn-media-offload' ),
			$code,
			wp_strip_all_tags( substr( (string) $body, 0, 300 ) )
		);
		return new WP_Error( 'neocdn_s3_http', $msg, array( 'status' => $code ) );
	}
}
