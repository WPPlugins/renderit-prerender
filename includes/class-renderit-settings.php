<?php
/**
 * Option storage and helpers.
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the single `renderit_settings` option.
 */
class Renderit_Settings {

	const OPTION = 'renderit_settings';

	/**
	 * Defaults. Recache archives is off by default so Free plans stay cheap.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'api_key'           => '',
			'account_email'     => '',
			'frontend_url'      => '',
			'framework'         => '',
			'recache_on_save'   => 1,
			'recache_home'      => 1,
			'recache_archives'  => 0,
			'remove_on_trash'   => 1,
			'post_types'        => array( 'post', 'page' ),
			'sitemap_url'       => '',
			'sitemap_rewrite'   => 1,
			'sitemap_precache'  => 1,
			'badge_optin'       => 0,
			'debounce_minutes'  => 5,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Merge and save values.
	 *
	 * @param array $values Values.
	 */
	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Whether the site is connected to a Renderit account.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== (string) self::get( 'api_key' );
	}

	/**
	 * Front-end base URL with no trailing slash. Falls back to the WordPress Site Address.
	 *
	 * @return string
	 */
	public static function frontend_base() {
		$url = (string) self::get( 'frontend_url' );
		if ( '' === $url ) {
			$url = home_url();
		}
		return untrailingslashit( $url );
	}

	/**
	 * Translate a WordPress URL into the matching front-end URL.
	 *
	 * @param string $url WordPress URL.
	 * @return string
	 */
	public static function to_frontend( $url ) {
		$wp_bases = array_unique(
			array(
				untrailingslashit( home_url() ),
				untrailingslashit( site_url() ),
			)
		);
		foreach ( $wp_bases as $base ) {
			if ( 0 === strpos( $url, $base ) ) {
				$path = substr( $url, strlen( $base ) );
				$url  = self::frontend_base() . ( '' === $path ? '/' : $path );
				break;
			}
		}
		/**
		 * Filter the front-end URL Renderit uses for a WordPress URL.
		 * Use this when your front end's routes differ from WordPress permalinks.
		 *
		 * @param string $url Front-end URL.
		 */
		return apply_filters( 'renderit_frontend_url', $url );
	}

	/**
	 * Mask an API key for display.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function mask( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) <= 8 ) {
			return str_repeat( '•', strlen( $key ) );
		}
		return substr( $key, 0, 8 ) . str_repeat( '•', 12 ) . substr( $key, -4 );
	}
}
