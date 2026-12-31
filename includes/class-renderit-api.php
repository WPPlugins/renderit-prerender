<?php
/**
 * Client for the Renderit WordPress API.
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over wp_remote_request. Every call returns array|WP_Error.
 */
class Renderit_API {

	const USAGE_TRANSIENT = 'renderit_usage';

	/**
	 * Send a request.
	 *
	 * @param string     $method   HTTP method.
	 * @param string     $path     Path under RENDERIT_API_BASE.
	 * @param array|null $body     JSON body.
	 * @param bool       $blocking Wait for the response.
	 * @param string     $key      API key override (used during connect).
	 * @return array|WP_Error
	 */
	public static function request( $method, $path, $body = null, $blocking = true, $key = null ) {
		$key  = null === $key ? (string) Renderit_Settings::get( 'api_key' ) : $key;
		$args = array(
			'method'   => $method,
			'timeout'  => $blocking ? 20 : 1,
			'blocking' => $blocking,
			'headers'  => array(
				'Accept'          => 'application/json',
				'Content-Type'    => 'application/json',
				'User-Agent'      => 'Renderit-WordPress/' . RENDERIT_VERSION . '; ' . home_url(),
				'X-Renderit-Site' => home_url(),
			),
		);
		if ( '' !== $key ) {
			$args['headers']['Authorization'] = 'Bearer ' . $key;
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( RENDERIT_API_BASE . $path, $args );
		if ( is_wp_error( $response ) || ! $blocking ) {
			return is_wp_error( $response ) ? $response : array();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( 401 === $code ) {
			return new WP_Error( 'renderit_unauthorized', __( 'Renderit rejected the API key. Reconnect your account.', 'renderit-prerender' ), $data );
		}
		if ( $code < 200 || $code >= 300 ) {
			$msg = isset( $data['detail'] ) && is_string( $data['detail'] ) ? $data['detail'] : sprintf( /* translators: %d: HTTP status */ __( 'Renderit returned HTTP %d.', 'renderit-prerender' ), $code );
			return new WP_Error( 'renderit_http_' . $code, $msg, $data );
		}
		return $data;
	}

	/**
	 * Plan and usage, cached for 10 minutes.
	 *
	 * @param bool $fresh Skip the cache.
	 * @return array|WP_Error
	 */
	public static function usage( $fresh = false ) {
		if ( ! Renderit_Settings::is_connected() ) {
			return new WP_Error( 'renderit_not_connected', __( 'Not connected.', 'renderit-prerender' ) );
		}
		$cached = get_transient( self::USAGE_TRANSIENT );
		if ( ! $fresh && is_array( $cached ) ) {
			return $cached;
		}
		$data = self::request( 'GET', '/usage' );
		if ( ! is_wp_error( $data ) ) {
			set_transient( self::USAGE_TRANSIENT, $data, 10 * MINUTE_IN_SECONDS );
		}
		return $data;
	}

	/**
	 * Queue URLs for recache (or removal) on Renderit.
	 *
	 * @param string[] $urls   Front-end URLs.
	 * @param string   $action recache|remove.
	 * @param string   $reason publish|sitemap|manual.
	 * @return array|WP_Error
	 */
	public static function recache( array $urls, $action = 'recache', $reason = 'publish' ) {
		$urls = array_values( array_unique( array_filter( $urls ) ) );
		if ( empty( $urls ) ) {
			return array( 'accepted' => 0 );
		}
		$result = array( 'accepted' => 0, 'queued_for_reset' => 0, 'skipped_unchanged' => 0 );
		foreach ( array_chunk( $urls, 500 ) as $chunk ) {
			$res = self::request(
				'POST',
				'/recache',
				array(
					'urls'   => $chunk,
					'action' => $action,
					'reason' => $reason,
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			foreach ( array_keys( $result ) as $k ) {
				$result[ $k ] += isset( $res[ $k ] ) ? (int) $res[ $k ] : 0;
			}
		}
		delete_transient( self::USAGE_TRANSIENT );
		return $result;
	}
}
