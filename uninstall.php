<?php
/**
 * Remove everything the plugin stored.
 *
 * @package Renderit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'renderit_settings', 'renderit_queue', 'renderit_log', 'renderit_sitemap_last' ) as $renderit_option ) {
	delete_option( $renderit_option );
}
delete_transient( 'renderit_usage' );
delete_metadata( 'user', 0, 'renderit_dismissed_warn', '', true );
delete_metadata( 'user', 0, 'renderit_dismissed_full', '', true );
wp_clear_scheduled_hook( 'renderit_flush_queue' );
wp_clear_scheduled_hook( 'renderit_sitemap_sync' );
