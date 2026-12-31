<?php
/**
 * Recache on publish, with grouping of repeated saves.
 *
 * Saves only add URLs to a queue. One cron event fires a few minutes after the
 * LAST save, so an editor clicking Update five times costs one render per URL.
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Watches post status changes and flushes a deduplicated queue to Renderit.
 */
class Renderit_Recache {

	const CRON_HOOK    = 'renderit_flush_queue';
	const QUEUE_OPTION = 'renderit_queue';
	const LOG_OPTION   = 'renderit_log';
	const LOG_SIZE     = 25;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'flush' ) );
		add_action( 'admin_post_renderit_recache_url', array( __CLASS__, 'manual' ) );
	}

	/**
	 * Is this post type handled?
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function handles( $post ) {
		if ( ! Renderit_Settings::is_connected() || ! $post instanceof WP_Post ) {
			return false;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		$types = (array) Renderit_Settings::get( 'post_types' );
		$obj   = get_post_type_object( $post->post_type );
		return in_array( $post->post_type, $types, true ) && $obj && $obj->public;
	}

	/**
	 * Publish, update, unpublish, trash.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( ! self::handles( $post ) ) {
			return;
		}

		if ( 'publish' === $new_status ) {
			if ( Renderit_Settings::get( 'recache_on_save' ) ) {
				self::queue( self::urls_for_post( $post ), 'recache' );
			}
			return;
		}

		if ( 'publish' === $old_status && Renderit_Settings::get( 'remove_on_trash' ) ) {
			// get_permalink on a trashed post returns a __trashed slug, so build it as published.
			$clone              = clone $post;
			$clone->post_status = 'publish';
			$clone->post_name   = preg_replace( '/__trashed(-\d+)?$/', '', $clone->post_name );
			self::queue( array( Renderit_Settings::to_frontend( get_permalink( $clone ) ) ), 'remove' );
			self::queue( self::related_urls( $post ), 'recache' );
		}
	}

	/**
	 * When a published post's URL changes, drop the old URL from the cache.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  After.
	 * @param WP_Post $post_before Before.
	 */
	public static function on_post_updated( $post_id, $post_after, $post_before ) {
		if ( ! self::handles( $post_after ) || 'publish' !== $post_before->post_status || 'publish' !== $post_after->post_status ) {
			return;
		}
		$old = get_permalink( $post_before );
		$new = get_permalink( $post_after );
		if ( $old && $new && $old !== $new && Renderit_Settings::get( 'remove_on_trash' ) ) {
			self::queue( array( Renderit_Settings::to_frontend( $old ) ), 'remove' );
		}
	}

	/**
	 * The post's URL plus the pages that list it.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	public static function urls_for_post( $post ) {
		$urls = array( Renderit_Settings::to_frontend( get_permalink( $post ) ) );
		return array_merge( $urls, self::related_urls( $post ) );
	}

	/**
	 * Homepage and (optionally) archives that list this post.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	public static function related_urls( $post ) {
		$urls = array();
		if ( Renderit_Settings::get( 'recache_home' ) ) {
			$urls[] = Renderit_Settings::frontend_base() . '/';
		}
		if ( Renderit_Settings::get( 'recache_archives' ) && 'post' === $post->post_type ) {
			$blog = (int) get_option( 'page_for_posts' );
			if ( $blog ) {
				$urls[] = Renderit_Settings::to_frontend( get_permalink( $blog ) );
			}
			foreach ( array( 'category', 'post_tag' ) as $tax ) {
				$terms = get_the_terms( $post, $tax );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$link = get_term_link( $term );
						if ( ! is_wp_error( $link ) ) {
							$urls[] = Renderit_Settings::to_frontend( $link );
						}
					}
				}
			}
		} elseif ( Renderit_Settings::get( 'recache_archives' ) ) {
			$archive = get_post_type_archive_link( $post->post_type );
			if ( $archive ) {
				$urls[] = Renderit_Settings::to_frontend( $archive );
			}
		}
		/**
		 * Filter the extra URLs recached when a post changes.
		 *
		 * @param string[] $urls Front-end URLs.
		 * @param WP_Post  $post Post.
		 */
		return (array) apply_filters( 'renderit_related_urls', $urls, $post );
	}

	/**
	 * Estimated renders per publish with the current settings (shown in the admin).
	 *
	 * @return int
	 */
	public static function estimate_per_publish() {
		$n = 1;
		if ( Renderit_Settings::get( 'recache_home' ) ) {
			++$n;
		}
		if ( Renderit_Settings::get( 'recache_archives' ) ) {
			$n += 3; // Blog index + a typical category and tag.
		}
		return $n;
	}

	/**
	 * Add URLs to the queue and (re)schedule the flush after the debounce window.
	 *
	 * @param string[] $urls   URLs.
	 * @param string   $action recache|remove.
	 */
	public static function queue( array $urls, $action ) {
		$queue = get_option( self::QUEUE_OPTION, array() );
		$queue = wp_parse_args( is_array( $queue ) ? $queue : array(), array( 'recache' => array(), 'remove' => array() ) );

		foreach ( array_filter( $urls ) as $url ) {
			$queue[ $action ][ $url ] = time();
			// A URL being removed shouldn't also be recached, and vice versa.
			$other = 'recache' === $action ? 'remove' : 'recache';
			unset( $queue[ $other ][ $url ] );
		}
		update_option( self::QUEUE_OPTION, $queue, false );

		$minutes = max( 1, (int) Renderit_Settings::get( 'debounce_minutes' ) );
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + $minutes * MINUTE_IN_SECONDS, self::CRON_HOOK );
	}

	/**
	 * Send the queue to Renderit. Runs from cron.
	 */
	public static function flush() {
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( empty( $queue ) || ! Renderit_Settings::is_connected() ) {
			return;
		}
		delete_option( self::QUEUE_OPTION );

		$failed = array( 'recache' => array(), 'remove' => array() );
		foreach ( array( 'remove', 'recache' ) as $action ) {
			$urls = isset( $queue[ $action ] ) ? array_keys( $queue[ $action ] ) : array();
			if ( empty( $urls ) ) {
				continue;
			}
			$res = Renderit_API::recache( $urls, $action, 'publish' );
			if ( is_wp_error( $res ) ) {
				$failed[ $action ] = $queue[ $action ];
				self::log( $urls, $action, 'error', $res->get_error_message() );
				continue;
			}
			$status = ! empty( $res['queued_for_reset'] ) ? 'waiting' : 'ok';
			self::log( $urls, $action, $status );
		}

		// Retry failures once the API is reachable again (network or 5xx).
		if ( ! empty( $failed['recache'] ) || ! empty( $failed['remove'] ) ) {
			update_option( self::QUEUE_OPTION, $failed, false );
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
	}

	/**
	 * Manual "Recache this URL" from the admin.
	 */
	public static function manual() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renderit-prerender' ), 403 );
		}
		check_admin_referer( 'renderit_recache_url' );
		$url = isset( $_POST['renderit_url'] ) ? esc_url_raw( wp_unslash( $_POST['renderit_url'] ) ) : '';
		$res = '' !== $url ? Renderit_API::recache( array( $url ), 'recache', 'manual' ) : new WP_Error( 'empty' );
		self::log( array( $url ), 'recache', is_wp_error( $res ) ? 'error' : 'ok' );
		wp_safe_redirect( Renderit_Connect::page_url( array( 'tab' => 'recache', 'renderit_notice' => is_wp_error( $res ) ? 'recache_failed' : 'recached' ) ) );
		exit;
	}

	/**
	 * Keep a short activity log for the admin screen.
	 *
	 * @param string[] $urls    URLs.
	 * @param string   $action  Action.
	 * @param string   $status  ok|waiting|error.
	 * @param string   $message Optional message.
	 */
	public static function log( array $urls, $action, $status, $message = '' ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		foreach ( $urls as $url ) {
			array_unshift(
				$log,
				array(
					'url'     => $url,
					'action'  => $action,
					'status'  => $status,
					'message' => $message,
					'time'    => time(),
				)
			);
		}
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_SIZE ), false );
	}
}
