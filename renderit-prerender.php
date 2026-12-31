<?php
/**
 * Plugin Name:       Renderit Prerender
 * Plugin URI:        https://renderit.now/
 * Description:       Serve search engines and AI crawlers a fully rendered copy of your headless (React, Next.js, Vue) front end. Recaches pages when you publish and keeps your sitemap in sync.
 * Version:           0.1.8
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Renderit
 * Author URI:        https://renderit.now
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       renderit-prerender
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

define( 'RENDERIT_VERSION', '0.1.8' );
define( 'RENDERIT_FILE', __FILE__ );
define( 'RENDERIT_DIR', plugin_dir_path( __FILE__ ) );
define( 'RENDERIT_URL', plugin_dir_url( __FILE__ ) );

if ( ! defined( 'RENDERIT_API_BASE' ) ) {
	// Can be overridden in wp-config.php (e.g. for staging).
	define( 'RENDERIT_API_BASE', 'https://renderit.now/api/v1/wp' );
}
if ( ! defined( 'RENDERIT_APP_URL' ) ) {
	define( 'RENDERIT_APP_URL', 'https://renderit.now' );
}

require_once RENDERIT_DIR . 'includes/class-renderit-settings.php';
require_once RENDERIT_DIR . 'includes/class-renderit-api.php';
require_once RENDERIT_DIR . 'includes/class-renderit-connect.php';
require_once RENDERIT_DIR . 'includes/class-renderit-recache.php';
require_once RENDERIT_DIR . 'includes/class-renderit-sitemap.php';
require_once RENDERIT_DIR . 'includes/class-renderit-admin.php';

add_action(
	'plugins_loaded',
	static function () {
		Renderit_Connect::init();
		Renderit_Recache::init();
		Renderit_Sitemap::init();
		if ( is_admin() ) {
			Renderit_Admin::init();
		}
	}
);

/**
 * Suggested privacy policy text in Settings › Privacy › Policy Guide.
 */
add_action(
	'admin_init',
	static function () {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for sites that use Renderit. Edit it to match your setup.', 'renderit-prerender' ) . '</p>';
		$content .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'renderit-prerender' ) . ' </strong>';
		$content .= esc_html__( 'We use Renderit (renderit.now), operated by Atholm, LLC in the United States, to serve search engines and AI crawlers a fully rendered copy of our public pages. Renderit loads our public pages and stores the rendered HTML, which can include personal data that appears publicly on those pages, such as author names or published comments. Renderit does not copy images and does not receive data about our visitors: only requests from search engine and AI crawlers are sent to it. Cached copies are replaced when a page changes and deleted when the page is removed. Renderit processes this data on our behalf under a data processing agreement.', 'renderit-prerender' ) . '</p>';
		wp_add_privacy_policy_content( 'Renderit', wp_kses_post( $content ) );
	}
);

register_activation_hook( __FILE__, array( 'Renderit_Sitemap', 'schedule' ) );

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( Renderit_Recache::CRON_HOOK );
		wp_clear_scheduled_hook( Renderit_Sitemap::CRON_HOOK );
	}
);
