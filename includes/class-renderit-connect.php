<?php
/**
 * Connect / disconnect flow.
 *
 * Flow: the admin ticks the consent box and clicks Connect. WordPress stores a
 * one-time state token and redirects to renderit.now/wp/connect. There the admin
 * signs in or creates a free account and approves. Renderit redirects back with
 * a short-lived code; WordPress exchanges code + state for a site-scoped API key
 * server to server, so the key never appears in a URL.
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles admin-post actions for connecting accounts.
 */
class Renderit_Connect {

	const STATE_PREFIX = 'renderit_state_';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_renderit_connect_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_renderit_connect_callback', array( __CLASS__, 'callback' ) );
		add_action( 'admin_post_renderit_manual_key', array( __CLASS__, 'manual_key' ) );
		add_action( 'admin_post_renderit_disconnect', array( __CLASS__, 'disconnect' ) );
	}

	/**
	 * Settings page URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function page_url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=renderit' ) );
	}

	/**
	 * Abort unless the current user may manage the plugin. Each caller verifies its own nonce.
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renderit-prerender' ), 403 );
		}
	}

	/**
	 * Step 1: send the admin to renderit.now. Nothing leaves the site before consent.
	 */
	public static function start() {
		self::guard();
		check_admin_referer( 'renderit_connect_start' );

		if ( empty( $_POST['renderit_consent'] ) ) {
			wp_safe_redirect( self::page_url( array( 'renderit_error' => 'consent' ) ) );
			exit;
		}

		$state = wp_generate_password( 40, false, false );
		set_transient( self::STATE_PREFIX . $state, get_current_user_id(), 15 * MINUTE_IN_SECONDS );

		$url = add_query_arg(
			array(
				'site'     => rawurlencode( home_url() ),
				'name'     => rawurlencode( get_bloginfo( 'name' ) ),
				'return'   => rawurlencode( admin_url( 'admin-post.php?action=renderit_connect_callback' ) ),
				'state'    => $state,
				'source'   => 'wp-plugin',
				'version'  => RENDERIT_VERSION,
			),
			RENDERIT_APP_URL . '/wp/connect'
		);

		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_renderit_host' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Let wp_safe_redirect() send the admin to the Renderit connect page.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_renderit_host( $hosts ) {
		$host = wp_parse_url( RENDERIT_APP_URL, PHP_URL_HOST );
		if ( $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * Step 2: Renderit sends the admin back with ?state=…&code=…
	 */
	public static function callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renderit-prerender' ), 403 );
		}

		// State token is the CSRF protection for this request (it replaces a nonce, since the request originates on renderit.now).
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$owner = '' !== $state ? get_transient( self::STATE_PREFIX . $state ) : false;
		delete_transient( self::STATE_PREFIX . $state );

		if ( false === $owner || (int) $owner !== get_current_user_id() || '' === $code ) {
			wp_safe_redirect( self::page_url( array( 'renderit_error' => 'state' ) ) );
			exit;
		}

		$res = Renderit_API::request(
			'POST',
			'/token',
			array(
				'code'  => $code,
				'state' => $state,
				'site'  => home_url(),
			),
			true,
			''
		);

		if ( is_wp_error( $res ) || empty( $res['api_key'] ) ) {
			wp_safe_redirect( self::page_url( array( 'renderit_error' => 'token' ) ) );
			exit;
		}

		Renderit_Settings::update(
			array(
				'api_key'       => sanitize_text_field( $res['api_key'] ),
				'account_email' => isset( $res['email'] ) ? sanitize_email( $res['email'] ) : '',
			)
		);
		delete_transient( Renderit_API::USAGE_TRANSIENT );

		wp_safe_redirect( self::page_url( array( 'tab' => 'setup', 'renderit_notice' => 'connected' ) ) );
		exit;
	}

	/**
	 * Fallback: paste an API key from the Renderit dashboard.
	 */
	public static function manual_key() {
		self::guard();
		check_admin_referer( 'renderit_manual_key' );

		if ( empty( $_POST['renderit_consent'] ) ) {
			wp_safe_redirect( self::page_url( array( 'renderit_error' => 'consent' ) ) );
			exit;
		}

		$key = isset( $_POST['renderit_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['renderit_api_key'] ) ) : '';
		$res = '' !== $key ? Renderit_API::request( 'GET', '/usage', null, true, $key ) : new WP_Error( 'empty' );

		if ( is_wp_error( $res ) ) {
			wp_safe_redirect( self::page_url( array( 'renderit_error' => 'key' ) ) );
			exit;
		}

		Renderit_Settings::update(
			array(
				'api_key'       => $key,
				'account_email' => isset( $res['email'] ) ? sanitize_email( $res['email'] ) : '',
			)
		);
		set_transient( Renderit_API::USAGE_TRANSIENT, $res, 10 * MINUTE_IN_SECONDS );

		wp_safe_redirect( self::page_url( array( 'tab' => 'setup', 'renderit_notice' => 'connected' ) ) );
		exit;
	}

	/**
	 * Disconnect: revoke the site key on Renderit (best effort) and forget it locally.
	 */
	public static function disconnect() {
		self::guard();
		check_admin_referer( 'renderit_disconnect' );

		Renderit_API::request( 'POST', '/disconnect', array( 'site' => home_url() ), false );
		Renderit_Settings::update(
			array(
				'api_key'       => '',
				'account_email' => '',
			)
		);
		delete_transient( Renderit_API::USAGE_TRANSIENT );
		delete_option( Renderit_Recache::QUEUE_OPTION );
		wp_clear_scheduled_hook( Renderit_Recache::CRON_HOOK );

		wp_safe_redirect( self::page_url( array( 'renderit_notice' => 'disconnected' ) ) );
		exit;
	}
}
