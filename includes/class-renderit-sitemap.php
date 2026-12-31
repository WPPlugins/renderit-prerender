<?php
/**
 * Sitemap sync: tells Renderit which front-end URLs exist and when each last changed,
 * so it can pre-cache new pages, drop removed ones and skip unchanged ones.
 *
 * Source is either the WordPress database (default, no loopback request needed)
 * or a sitemap URL (e.g. the one Yoast SEO or Rank Math generates).
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Daily sync of the URL list.
 */
class Renderit_Sitemap {

	const CRON_HOOK   = 'renderit_sitemap_sync';
	const LAST_OPTION = 'renderit_sitemap_last';
	const MAX_URLS    = 50000;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync' ) );
		add_action( 'admin_post_renderit_sitemap_sync', array( __CLASS__, 'manual' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Ensure the daily event exists.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Detect the sitemap index, asking the plugin that generates it for its URL,
	 * so the address is right with or without pretty permalinks.
	 *
	 * @return array{label:string,url:string} Empty url when no sitemap index is available.
	 */
	public static function detect() {
		if ( class_exists( 'WPSEO_Sitemaps_Router' ) && method_exists( 'WPSEO_Sitemaps_Router', 'get_base_url' ) ) {
			return array( 'label' => 'Yoast SEO', 'url' => WPSEO_Sitemaps_Router::get_base_url( 'sitemap_index.xml' ) );
		}
		if ( class_exists( '\RankMath\Sitemap\Router' ) && method_exists( '\RankMath\Sitemap\Router', 'get_base_url' ) ) {
			return array( 'label' => 'Rank Math', 'url' => \RankMath\Sitemap\Router::get_base_url( 'sitemap_index.xml' ) );
		}
		if ( function_exists( 'wp_sitemaps_get_server' ) ) {
			$server = wp_sitemaps_get_server();
			if ( $server && $server->sitemaps_enabled() ) {
				return array( 'label' => 'WordPress core', 'url' => $server->index->get_index_url() );
			}
		}
		return array( 'label' => __( 'None found', 'renderit-prerender' ), 'url' => '' );
	}

	/**
	 * URLs from the database: published posts of the enabled types, plus the homepage.
	 *
	 * @return array<int,array{url:string,lastmod:string}>
	 */
	public static function urls_from_db() {
		$out   = array(
			array(
				'url'     => Renderit_Settings::frontend_base() . '/',
				'lastmod' => '',
			),
		);
		$types = array_values( array_filter( (array) Renderit_Settings::get( 'post_types' ), 'post_type_exists' ) );
		if ( empty( $types ) ) {
			return $out;
		}
		$paged = 1;
		do {
			$q = new WP_Query(
				array(
					'post_type'              => $types,
					'post_status'            => 'publish',
					'posts_per_page'         => 500,
					'paged'                  => $paged,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'update_post_meta_cache' => false,
					'has_password'           => false,
				)
			);
			foreach ( $q->posts as $post ) {
				$out[] = array(
					'url'     => Renderit_Settings::to_frontend( get_permalink( $post ) ),
					'lastmod' => get_post_modified_time( 'c', true, $post ),
				);
			}
			++$paged;
		} while ( count( $q->posts ) === 500 && count( $out ) < self::MAX_URLS );

		return array_slice( $out, 0, self::MAX_URLS );
	}

	/**
	 * URLs from a sitemap or sitemap index (one level of nesting).
	 *
	 * @param string $url Sitemap URL.
	 * @return array|WP_Error
	 */
	public static function urls_from_sitemap( $url ) {
		$xml = self::fetch_xml( $url );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		$out     = array();
		$rewrite = (bool) Renderit_Settings::get( 'sitemap_rewrite' );

		$children = array();
		if ( 'sitemapindex' === $xml->getName() ) {
			foreach ( $xml->sitemap as $sm ) {
				$children[] = (string) $sm->loc;
			}
		} else {
			$children = array( $xml );
		}

		foreach ( array_slice( $children, 0, 100 ) as $child ) {
			$doc = $child instanceof SimpleXMLElement ? $child : self::fetch_xml( $child );
			if ( is_wp_error( $doc ) ) {
				continue;
			}
			foreach ( $doc->url as $u ) {
				$loc   = trim( (string) $u->loc );
				$out[] = array(
					'url'     => $rewrite ? Renderit_Settings::to_frontend( $loc ) : $loc,
					'lastmod' => isset( $u->lastmod ) ? (string) $u->lastmod : '',
				);
				if ( count( $out ) >= self::MAX_URLS ) {
					break 2;
				}
			}
		}
		return $out;
	}

	/**
	 * Fetch and parse an XML document safely.
	 *
	 * @param string $url URL.
	 * @return SimpleXMLElement|WP_Error
	 */
	private static function fetch_xml( $url ) {
		$res = wp_safe_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'renderit_sitemap_http', __( 'Sitemap could not be loaded.', 'renderit-prerender' ) );
		}
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( wp_remote_retrieve_body( $res ), 'SimpleXMLElement', LIBXML_NONET );
		libxml_use_internal_errors( $prev );
		if ( false === $xml ) {
			return new WP_Error( 'renderit_sitemap_xml', __( 'Sitemap is not valid XML.', 'renderit-prerender' ) );
		}
		return $xml;
	}

	/**
	 * Run a sync. Renderit diffs the list against what it holds and only renders new or changed URLs.
	 *
	 * @return array|WP_Error
	 */
	public static function sync() {
		if ( ! Renderit_Settings::is_connected() ) {
			return new WP_Error( 'renderit_not_connected', __( 'Not connected.', 'renderit-prerender' ) );
		}
		$source = (string) Renderit_Settings::get( 'sitemap_url' );
		$urls   = '' === $source ? self::urls_from_db() : self::urls_from_sitemap( $source );

		if ( is_wp_error( $urls ) ) {
			$result = array(
				'time'  => time(),
				'error' => $urls->get_error_message(),
			);
		} else {
			$res    = Renderit_API::request(
				'POST',
				'/sitemap',
				array(
					'urls'     => $urls,
					'precache' => (bool) Renderit_Settings::get( 'sitemap_precache' ),
				)
			);
			$result = is_wp_error( $res )
				? array( 'time' => time(), 'error' => $res->get_error_message(), 'total' => count( $urls ) )
				: array_merge( array( 'time' => time(), 'total' => count( $urls ) ), $res );
		}
		update_option( self::LAST_OPTION, $result, false );
		delete_transient( Renderit_API::USAGE_TRANSIENT );
		return $result;
	}

	/**
	 * "Sync now" button.
	 */
	public static function manual() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renderit-prerender' ), 403 );
		}
		check_admin_referer( 'renderit_sitemap_sync' );
		$res = self::sync();
		wp_safe_redirect( Renderit_Connect::page_url( array( 'tab' => 'sitemap', 'renderit_notice' => is_wp_error( $res ) || isset( $res['error'] ) ? 'sync_failed' : 'synced' ) ) );
		exit;
	}
}
