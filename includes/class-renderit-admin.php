<?php
/**
 * Admin screens, settings and notices.
 *
 * @package Renderit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Renderit admin page.
 */
class Renderit_Admin {

	const TABS = array( 'overview', 'recache', 'sitemap', 'setup', 'migration' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_renderit_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'usage_notice' ) );
		add_action( 'wp_ajax_renderit_dismiss', array( __CLASS__, 'dismiss' ) );
		add_action( 'wp_ajax_renderit_bot_test', array( __CLASS__, 'ajax_bot_test' ) );
		add_action( 'wp_ajax_renderit_compare', array( __CLASS__, 'ajax_compare' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RENDERIT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Renderit', 'renderit-prerender' ),
			__( 'Renderit', 'renderit-prerender' ),
			'manage_options',
			'renderit',
			array( __CLASS__, 'page' ),
			'dashicons-performance',
			81
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( Renderit_Connect::page_url() ) . '">' . esc_html__( 'Settings', 'renderit-prerender' ) . '</a>' );
		return $links;
	}

	/**
	 * CSS and JS for our page (and the dismiss script everywhere a notice can show).
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		wp_enqueue_script( 'renderit-admin', RENDERIT_URL . 'assets/admin.js', array(), RENDERIT_VERSION, true );
		wp_localize_script(
			'renderit-admin',
			'RenderitAdmin',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'renderit_ajax' ),
				'i18n'  => array(
					'running' => __( 'Running…', 'renderit-prerender' ),
					'failed'  => __( 'The test could not run. Check your connection and try again.', 'renderit-prerender' ),
				),
			)
		);
		if ( 'toplevel_page_renderit' === $hook ) {
			wp_enqueue_style( 'renderit-admin', RENDERIT_URL . 'assets/admin.css', array(), RENDERIT_VERSION );
		}
	}

	/**
	 * Save settings from any tab. Only the fields present on that tab are changed.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'renderit-prerender' ), 403 );
		}
		check_admin_referer( 'renderit_save' );

		$tab    = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'overview';
		$fields = isset( $_POST['fields'] ) ? array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_POST['fields'] ) ) ) ) : array();
		$in     = isset( $_POST['renderit'] ) && is_array( $_POST['renderit'] ) ? wp_unslash( $_POST['renderit'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.
		$out    = array();

		$bools = array( 'recache_on_save', 'recache_home', 'recache_archives', 'remove_on_trash', 'sitemap_rewrite', 'sitemap_precache', 'badge_optin' );
		foreach ( $fields as $f ) {
			if ( in_array( $f, $bools, true ) ) {
				$out[ $f ] = empty( $in[ $f ] ) ? 0 : 1;
			} elseif ( 'frontend_url' === $f || 'sitemap_url' === $f ) {
				$out[ $f ] = isset( $in[ $f ] ) ? untrailingslashit( esc_url_raw( trim( $in[ $f ] ) ) ) : '';
			} elseif ( 'framework' === $f ) {
				$out[ $f ] = isset( $in[ $f ] ) ? sanitize_key( $in[ $f ] ) : '';
			} elseif ( 'debounce_minutes' === $f ) {
				$out[ $f ] = isset( $in[ $f ] ) ? min( 60, max( 1, absint( $in[ $f ] ) ) ) : 5;
			} elseif ( 'post_types' === $f ) {
				$types     = isset( $in['post_types'] ) ? (array) $in['post_types'] : array();
				$out[ $f ] = array_values( array_filter( array_map( 'sanitize_key', $types ), 'post_type_exists' ) );
			}
		}
		Renderit_Settings::update( $out );

		wp_safe_redirect( Renderit_Connect::page_url( array( 'tab' => $tab, 'renderit_notice' => 'saved' ) ) );
		exit;
	}

	/**
	 * Admin-wide notice at 80% and 100% of the monthly renders. Dismissible per billing period.
	 */
	public static function usage_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! Renderit_Settings::is_connected() ) {
			return;
		}
		$u = get_transient( Renderit_API::USAGE_TRANSIENT ); // Never call the API on every admin page; use the cache only.
		if ( ! is_array( $u ) || empty( $u['renders_limit'] ) ) {
			return;
		}
		$pct = (int) floor( 100 * (int) $u['renders_used'] / max( 1, (int) $u['renders_limit'] ) );
		if ( $pct < 80 ) {
			return;
		}
		$level  = $pct >= 100 ? 'full' : 'warn';
		$period = isset( $u['period_end'] ) ? (string) $u['period_end'] : '';
		$key    = 'renderit_dismissed_' . $level;
		if ( get_user_meta( get_current_user_id(), $key, true ) === $period ) {
			return;
		}
		$plans = RENDERIT_APP_URL . '/?source=wp-plugin#pricing';
		echo '<div class="notice ' . ( 'full' === $level ? 'notice-warning' : 'notice-info' ) . ' is-dismissible renderit-dismiss" data-level="' . esc_attr( $level ) . '" data-period="' . esc_attr( $period ) . '"><p>';
		if ( 'full' === $level ) {
			printf(
				/* translators: %s: number of pages waiting */
				esc_html__( 'Renderit: you have used this month\'s renders. Bots still get your cached pages, and nothing on your site breaks. %s pages are waiting to refresh until your renders reset.', 'renderit-prerender' ),
				esc_html( number_format_i18n( isset( $u['pending_refresh'] ) ? (int) $u['pending_refresh'] : 0 ) )
			);
		} else {
			printf(
				/* translators: %d: percent used */
				esc_html__( 'Renderit: you have used %d%% of this month\'s renders.', 'renderit-prerender' ),
				(int) $pct
			);
		}
		echo ' <a href="' . esc_url( $plans ) . '" target="_blank" rel="noopener">' . esc_html__( 'See plans', 'renderit-prerender' ) . '</a></p></div>';
	}

	/**
	 * Remember a dismissed usage notice for this billing period.
	 */
	public static function dismiss() {
		check_ajax_referer( 'renderit_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$level  = isset( $_POST['level'] ) && 'full' === sanitize_key( wp_unslash( $_POST['level'] ) ) ? 'full' : 'warn';
		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		update_user_meta( get_current_user_id(), 'renderit_dismissed_' . $level, $period );
		wp_send_json_success();
	}

	/**
	 * Bot test: Renderit fetches the URL as Googlebot, with and without prerendering.
	 */
	public static function ajax_bot_test() {
		check_ajax_referer( 'renderit_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : Renderit_Settings::frontend_base() . '/';
		$res = Renderit_API::request( 'POST', '/bot-test', array( 'url' => $url ) );
		is_wp_error( $res ) ? wp_send_json_error( array( 'message' => $res->get_error_message() ) ) : wp_send_json_success( $res );
	}

	/**
	 * Migration check: compare what bots see on a WordPress page and on its new front-end page.
	 */
	public static function ajax_compare() {
		check_ajax_referer( 'renderit_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$a   = isset( $_POST['wp_url'] ) ? esc_url_raw( wp_unslash( $_POST['wp_url'] ) ) : '';
		$b   = isset( $_POST['new_url'] ) ? esc_url_raw( wp_unslash( $_POST['new_url'] ) ) : '';
		$res = ( '' === $a || '' === $b ) ? new WP_Error( 'empty', __( 'Enter both URLs.', 'renderit-prerender' ) ) : Renderit_API::request( 'POST', '/compare', array( 'wp_url' => $a, 'new_url' => $b ) );
		is_wp_error( $res ) ? wp_send_json_error( array( 'message' => $res->get_error_message() ) ) : wp_send_json_success( $res );
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Main page.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only query args.
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';
		$notice = isset( $_GET['renderit_notice'] ) ? sanitize_key( $_GET['renderit_notice'] ) : '';
		$error  = isset( $_GET['renderit_error'] ) ? sanitize_key( $_GET['renderit_error'] ) : '';
		// phpcs:enable
		$tab = in_array( $tab, self::TABS, true ) ? $tab : 'overview';

		echo '<div class="wrap renderit-wrap">';
		self::messages( $notice, $error );

		if ( ! Renderit_Settings::is_connected() ) {
			self::welcome();
			echo '</div>';
			return;
		}

		$usage = Renderit_API::usage( 'overview' === $tab );
		$email = (string) Renderit_Settings::get( 'account_email' );

		echo '<div class="rdt-head"><h1>' . esc_html__( 'Renderit', 'renderit-prerender' ) . '</h1>';
		if ( is_wp_error( $usage ) ) {
			echo '<span class="rdt-pill rdt-pill--bad">' . esc_html( $usage->get_error_message() ) . '</span>';
		} else {
			echo '<span class="rdt-pill rdt-pill--ok">' . esc_html__( 'Connected · bots see prerendered pages', 'renderit-prerender' ) . '</span>';
		}
		echo '<span class="rdt-account">';
		if ( '' !== $email ) {
			/* translators: %s: email */
			echo esc_html( sprintf( __( 'Account: %s', 'renderit-prerender' ), $email ) ) . ' · ';
		}
		echo '<a href="' . esc_url( RENDERIT_APP_URL . '/app/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open Renderit dashboard ↗', 'renderit-prerender' ) . '</a></span></div>';

		$labels = array(
			'overview'  => __( 'Overview', 'renderit-prerender' ),
			'recache'   => __( 'Recache', 'renderit-prerender' ),
			'sitemap'   => __( 'Sitemap', 'renderit-prerender' ),
			'setup'     => __( 'Front-end setup', 'renderit-prerender' ),
			'migration' => __( 'Migration check', 'renderit-prerender' ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $labels as $slug => $label ) {
			echo '<a href="' . esc_url( Renderit_Connect::page_url( array( 'tab' => $slug ) ) ) . '" class="nav-tab' . ( $slug === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav><div class="rdt-grid">';

		switch ( $tab ) {
			case 'recache':
				self::card_recache_settings();
				self::card_activity();
				break;
			case 'sitemap':
				self::card_sitemap( true );
				break;
			case 'setup':
				self::card_connection();
				self::card_setup( true );
				break;
			case 'migration':
				self::card_migration( true );
				break;
			default:
				self::card_usage( $usage );
				self::card_connection();
				self::card_activity();
				self::card_sitemap( false );
				self::card_setup( false );
				self::card_migration( false );
		}
		echo '</div>';
		self::footer();
		echo '</div>';
	}

	/**
	 * Success and error messages from redirects.
	 *
	 * @param string $notice Notice code.
	 * @param string $error  Error code.
	 */
	private static function messages( $notice, $error ) {
		$notices = array(
			'connected'      => __( 'Connected to Renderit. Next, point the plugin at your front end.', 'renderit-prerender' ),
			'disconnected'   => __( 'Disconnected. Nothing more will be sent to Renderit.', 'renderit-prerender' ),
			'saved'          => __( 'Settings saved.', 'renderit-prerender' ),
			'recached'       => __( 'URL sent for recaching.', 'renderit-prerender' ),
			'recache_failed' => __( 'Recache failed. Try again shortly.', 'renderit-prerender' ),
			'synced'         => __( 'Sitemap synced.', 'renderit-prerender' ),
			'sync_failed'    => __( 'Sitemap sync failed. See details below.', 'renderit-prerender' ),
		);
		$errors  = array(
			'consent' => __( 'Please tick the box to agree before connecting.', 'renderit-prerender' ),
			'state'   => __( 'The connection request expired or did not match. Please try again.', 'renderit-prerender' ),
			'token'   => __( 'Renderit could not finish connecting. Please try again.', 'renderit-prerender' ),
			'key'     => __( 'That API key was not accepted.', 'renderit-prerender' ),
		);
		if ( isset( $notices[ $notice ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notices[ $notice ] ) . '</p></div>';
		}
		if ( isset( $errors[ $error ] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $errors[ $error ] ) . '</p></div>';
		}
	}

	/**
	 * Card wrapper open.
	 *
	 * @param string $title Title.
	 * @param string $label Gold label.
	 * @param string $mod   Extra class.
	 */
	private static function card_open( $title, $label = '', $mod = '' ) {
		echo '<section class="rdt-card ' . esc_attr( $mod ) . '"><div class="rdt-card__head"><span class="rdt-dot" aria-hidden="true"></span><h2>' . esc_html( $title ) . '</h2>';
		if ( '' !== $label ) {
			echo '<span class="rdt-label">' . esc_html( $label ) . '</span>';
		}
		echo '</div><div class="rdt-card__body">';
	}

	/**
	 * Card wrapper close.
	 */
	private static function card_close() {
		echo '</div></section>';
	}

	/**
	 * Settings form open, listing the fields this form owns.
	 *
	 * @param string   $tab    Tab to return to.
	 * @param string[] $fields Field keys.
	 */
	private static function form_open( $tab, array $fields ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'renderit_save' );
		echo '<input type="hidden" name="action" value="renderit_save"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><input type="hidden" name="fields" value="' . esc_attr( implode( ',', $fields ) ) . '">';
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 */
	private static function checkbox( $key, $label ) {
		echo '<label class="rdt-check"><input type="checkbox" name="renderit[' . esc_attr( $key ) . ']" value="1"' . checked( (bool) Renderit_Settings::get( $key ), true, false ) . '> <span>' . esc_html( $label ) . '</span></label>';
	}

	/**
	 * Not connected: welcome, consent and connect.
	 */
	private static function welcome() {
		echo '<div class="rdt-welcome">';
		echo '<p class="rdt-eyebrow">' . esc_html__( 'Free up to 2,000 renders a month · no credit card', 'renderit-prerender' ) . '</p>';
		echo '<h1>' . esc_html__( 'Is Googlebot seeing a blank page on your headless site?', 'renderit-prerender' ) . '</h1>';
		echo '<p>' . esc_html__( 'If your front end is built in React, Next.js, Vue or another JavaScript framework, search engines and AI crawlers may see an empty shell instead of your content. Renderit serves them a fully rendered copy of every page, and this plugin keeps it fresh whenever you publish.', 'renderit-prerender' ) . '</p>';

		$consent = sprintf(
			/* translators: 1: terms link, 2: privacy link */
			__( 'I agree to send this site\'s page URLs and basic site details to renderit.now for prerendering. %1$s · %2$s', 'renderit-prerender' ),
			'<a href="' . esc_url( RENDERIT_APP_URL . '/terms.html' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Terms', 'renderit-prerender' ) . '</a>',
			'<a href="' . esc_url( RENDERIT_APP_URL . '/privacy.html' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy', 'renderit-prerender' ) . '</a>'
		);
		$allowed = array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rdt-connect">';
		wp_nonce_field( 'renderit_connect_start' );
		echo '<input type="hidden" name="action" value="renderit_connect_start">';
		echo '<label class="rdt-check"><input type="checkbox" name="renderit_consent" value="1" required> <span>' . wp_kses( $consent, $allowed ) . '</span></label>';
		echo '<p><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Connect free Renderit account', 'renderit-prerender' ) . '</button></p>';
		echo '</form>';

		echo '<details class="rdt-manual"><summary>' . esc_html__( 'I already have an API key', 'renderit-prerender' ) . '</summary>';
		echo '<p class="rdt-muted">' . esc_html__( 'Already using Renderit on your front end? Paste the same API key your middleware uses, so publishing refreshes the pages crawlers actually get.', 'renderit-prerender' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'renderit_manual_key' );
		echo '<input type="hidden" name="action" value="renderit_manual_key">';
		echo '<p><label for="renderit_api_key">' . esc_html__( 'API key (Renderit dashboard › API Keys)', 'renderit-prerender' ) . '</label><br><input type="password" id="renderit_api_key" name="renderit_api_key" class="regular-text" autocomplete="off" required></p>';
		echo '<label class="rdt-check"><input type="checkbox" name="renderit_consent" value="1" required> <span>' . wp_kses( $consent, $allowed ) . '</span></label>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Connect with key', 'renderit-prerender' ) . '</button></p></form></details>';
		echo '</div>';
	}

	/**
	 * Plan and usage.
	 *
	 * @param array|WP_Error $u Usage.
	 */
	private static function card_usage( $u ) {
		$plan = ! is_wp_error( $u ) && ! empty( $u['plan_label'] ) ? $u['plan_label'] : __( 'Plan', 'renderit-prerender' );
		self::card_open( __( 'Plan & usage', 'renderit-prerender' ), $plan );
		if ( is_wp_error( $u ) ) {
			echo '<p>' . esc_html( $u->get_error_message() ) . '</p>';
			self::card_close();
			return;
		}
		$used  = (int) ( $u['renders_used'] ?? 0 );
		$limit = (int) ( $u['renders_limit'] ?? 0 );
		$pct   = $limit ? min( 100, (int) round( 100 * $used / $limit ) ) : 0;
		$reset = ! empty( $u['period_end'] ) ? date_i18n( get_option( 'date_format' ), strtotime( $u['period_end'] ) ) : '';
		$wait  = (int) ( $u['pending_refresh'] ?? 0 );

		echo '<p class="rdt-big"><strong>' . esc_html( number_format_i18n( $used ) ) . '</strong> ';
		/* translators: %s: monthly render limit */
		echo '<span class="rdt-muted">' . esc_html( sprintf( __( 'of %s renders this month', 'renderit-prerender' ), number_format_i18n( $limit ) ) ) . '</span></p>';
		echo '<div class="rdt-meter" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( $pct ) . '"><span style="width:' . esc_attr( $pct ) . '%"></span></div>';
		if ( $wait > 0 ) {
			/* translators: 1: pages waiting, 2: reset date */
			echo '<p class="rdt-waiting">' . esc_html( sprintf( __( '%1$s pages waiting to refresh · resets %2$s', 'renderit-prerender' ), number_format_i18n( $wait ), $reset ) ) . '</p>';
		}
		echo '<p class="rdt-muted">';
		if ( $reset ) {
			/* translators: %s: date */
			echo esc_html( sprintf( __( 'Resets %s.', 'renderit-prerender' ), $reset ) ) . ' ';
		}
		echo esc_html__( 'Bots served from cache are free. If you reach the limit, bots keep getting your cached pages and nothing breaks.', 'renderit-prerender' ) . '</p>';
		echo '<p><a class="rdt-btn" href="' . esc_url( RENDERIT_APP_URL . '/?source=wp-plugin#pricing' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See plans on renderit.now ↗', 'renderit-prerender' ) . '</a></p>';
		self::card_close();
	}

	/**
	 * Connection details.
	 */
	private static function card_connection() {
		self::card_open( __( 'Connection', 'renderit-prerender' ), __( 'Live', 'renderit-prerender' ) );
		self::form_open( 'setup', array( 'frontend_url', 'framework' ) );
		$frameworks = array(
			''           => __( 'Choose…', 'renderit-prerender' ),
			'nextjs'     => 'Next.js',
			'react'      => 'React (Vite / CRA)',
			'nuxt'       => 'Nuxt / Vue',
			'sveltekit'  => 'SvelteKit',
			'astro'      => 'Astro',
			'gatsby'     => 'Gatsby',
			'other'      => __( 'Other', 'renderit-prerender' ),
		);
		echo '<p><label for="rdt-front">' . esc_html__( 'Front-end site (where visitors and bots go)', 'renderit-prerender' ) . '</label><input id="rdt-front" class="rdt-field" type="url" name="renderit[frontend_url]" placeholder="https://www.example.com" value="' . esc_attr( Renderit_Settings::get( 'frontend_url' ) ) . '"></p>';
		echo '<p><label for="rdt-fw">' . esc_html__( 'Front end runs on', 'renderit-prerender' ) . '</label><select id="rdt-fw" class="rdt-field" name="renderit[framework]">';
		foreach ( $frameworks as $val => $label ) {
			echo '<option value="' . esc_attr( $val ) . '"' . selected( Renderit_Settings::get( 'framework' ), $val, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label>' . esc_html__( 'API key', 'renderit-prerender' ) . '</label><code class="rdt-field">' . esc_html( Renderit_Settings::mask( Renderit_Settings::get( 'api_key' ) ) ) . '</code></p>';
		echo '<p><button class="rdt-btn2" type="submit">' . esc_html__( 'Save', 'renderit-prerender' ) . '</button></p></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rdt-disconnect">';
		wp_nonce_field( 'renderit_disconnect' );
		echo '<input type="hidden" name="action" value="renderit_disconnect"><button class="rdt-btn2" type="submit">' . esc_html__( 'Disconnect', 'renderit-prerender' ) . '</button></form>';
		self::card_close();
	}

	/**
	 * Recache settings.
	 */
	private static function card_recache_settings() {
		self::card_open( __( 'Recache on publish', 'renderit-prerender' ), __( 'All plans', 'renderit-prerender' ) );
		self::form_open( 'recache', array( 'recache_on_save', 'recache_home', 'recache_archives', 'remove_on_trash', 'post_types', 'debounce_minutes' ) );
		self::checkbox( 'recache_on_save', __( 'Recache a page when it is published or updated', 'renderit-prerender' ) );
		self::checkbox( 'recache_home', __( 'Also recache the homepage', 'renderit-prerender' ) );
		self::checkbox( 'recache_archives', __( 'Also recache the blog index, categories and tags (uses more renders)', 'renderit-prerender' ) );
		self::checkbox( 'remove_on_trash', __( 'Remove from cache when trashed, unpublished or moved', 'renderit-prerender' ) );

		echo '<fieldset><legend>' . esc_html__( 'Content types', 'renderit-prerender' ) . '</legend>';
		$selected = (array) Renderit_Settings::get( 'post_types' );
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
			if ( 'attachment' === $pt->name ) {
				continue;
			}
			echo '<label class="rdt-check rdt-inline"><input type="checkbox" name="renderit[post_types][]" value="' . esc_attr( $pt->name ) . '"' . checked( in_array( $pt->name, $selected, true ), true, false ) . '> ' . esc_html( $pt->labels->name ) . '</label>';
		}
		echo '</fieldset>';

		echo '<p><label for="rdt-debounce">' . esc_html__( 'Wait this many minutes after the last save before recaching', 'renderit-prerender' ) . '</label> <input id="rdt-debounce" class="small-text" type="number" min="1" max="60" name="renderit[debounce_minutes]" value="' . esc_attr( Renderit_Settings::get( 'debounce_minutes' ) ) . '"></p>';
		/* translators: %d: renders */
		echo '<p class="rdt-muted">' . esc_html( sprintf( _n( 'About %d render per publish with these settings. Repeated saves are grouped into one.', 'About %d renders per publish with these settings. Repeated saves are grouped into one.', Renderit_Recache::estimate_per_publish(), 'renderit-prerender' ), Renderit_Recache::estimate_per_publish() ) ) . '</p>';
		echo '<p><button class="rdt-btn" type="submit">' . esc_html__( 'Save', 'renderit-prerender' ) . '</button></p></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="rdt-row">';
		wp_nonce_field( 'renderit_recache_url' );
		echo '<input type="hidden" name="action" value="renderit_recache_url"><label class="screen-reader-text" for="rdt-recache-url">' . esc_html__( 'URL to recache', 'renderit-prerender' ) . '</label><input id="rdt-recache-url" class="rdt-field" type="url" name="renderit_url" placeholder="' . esc_attr( Renderit_Settings::frontend_base() . '/' ) . '" required><button class="rdt-btn2" type="submit">' . esc_html__( 'Recache now', 'renderit-prerender' ) . '</button></form>';
		self::card_close();
	}

	/**
	 * Recent activity.
	 */
	private static function card_activity() {
		$log   = get_option( Renderit_Recache::LOG_OPTION, array() );
		$queue = get_option( Renderit_Recache::QUEUE_OPTION, array() );
		$n     = is_array( $queue ) ? count( $queue['recache'] ?? array() ) + count( $queue['remove'] ?? array() ) : 0;
		self::card_open( __( 'Recent activity', 'renderit-prerender' ), $n ? sprintf( /* translators: %d: queued */ __( '%d queued', 'renderit-prerender' ), $n ) : '' );
		if ( empty( $log ) ) {
			echo '<p class="rdt-muted">' . esc_html__( 'Nothing yet. Publish or update a post and it will appear here a few minutes later.', 'renderit-prerender' ) . '</p>';
		} else {
			echo '<ul class="rdt-log">';
			foreach ( array_slice( $log, 0, 8 ) as $row ) {
				$path   = wp_parse_url( $row['url'], PHP_URL_PATH );
				$status = array(
					'ok'      => 'remove' === $row['action'] ? __( 'Removed', 'renderit-prerender' ) : __( 'Recached', 'renderit-prerender' ),
					'waiting' => __( 'Waiting for reset', 'renderit-prerender' ),
					'error'   => __( 'Failed, will retry', 'renderit-prerender' ),
				);
				echo '<li><span>' . esc_html( $path ? $path : $row['url'] ) . '</span><span class="rdt-st rdt-st--' . esc_attr( $row['status'] ) . '">' . esc_html( ( $status[ $row['status'] ] ?? $row['status'] ) . ' · ' . human_time_diff( $row['time'] ) ) . '</span></li>';
			}
			echo '</ul>';
		}
		self::card_close();
	}

	/**
	 * Sitemap sync.
	 *
	 * @param bool $full Show settings.
	 */
	private static function card_sitemap( $full ) {
		$last     = get_option( Renderit_Sitemap::LAST_OPTION, array() );
		$detected = Renderit_Sitemap::detect();
		$label    = ! empty( $last['total'] ) ? sprintf( /* translators: %s: count */ __( '%s URLs', 'renderit-prerender' ), number_format_i18n( (int) $last['total'] ) ) : '';
		self::card_open( __( 'Sitemap sync', 'renderit-prerender' ), $label );

		$source = (string) Renderit_Settings::get( 'sitemap_url' );
		echo '<p>' . esc_html__( 'Source:', 'renderit-prerender' ) . ' <strong>' . esc_html( '' === $source ? __( 'Published content in WordPress', 'renderit-prerender' ) : $source ) . '</strong></p>';

		if ( ! empty( $last['time'] ) ) {
			if ( ! empty( $last['error'] ) ) {
				echo '<p class="rdt-st--error">' . esc_html( $last['error'] ) . '</p>';
			} else {
				printf(
					'<p class="rdt-muted">%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: time ago, 2: new, 3: changed, 4: removed, 5: unchanged */
							__( 'Last sync %1$s ago · %2$d new, %3$d changed, %4$d removed, %5$d unchanged (not re-rendered)', 'renderit-prerender' ),
							human_time_diff( (int) $last['time'] ),
							(int) ( $last['added'] ?? 0 ),
							(int) ( $last['changed'] ?? 0 ),
							(int) ( $last['removed'] ?? 0 ),
							(int) ( $last['unchanged'] ?? 0 )
						)
					)
				);
			}
		}

		if ( $full ) {
			self::form_open( 'sitemap', array( 'sitemap_url', 'sitemap_rewrite', 'sitemap_precache' ) );
			echo '<p><label for="rdt-sm">' . esc_html__( 'Sitemap URL (leave empty to use published content directly)', 'renderit-prerender' ) . '</label><input id="rdt-sm" class="rdt-field" type="url" name="renderit[sitemap_url]" value="' . esc_attr( $source ) . '" placeholder="' . esc_attr( $detected['url'] ) . '"></p>';
			if ( '' !== $detected['url'] ) {
				/* translators: 1: sitemap source, 2: url */
				echo '<p class="rdt-muted">' . esc_html( sprintf( __( 'Detected: %1$s sitemap at %2$s', 'renderit-prerender' ), $detected['label'], $detected['url'] ) ) . '</p>';
			}
			self::checkbox( 'sitemap_rewrite', __( 'Rewrite sitemap URLs to the front-end domain', 'renderit-prerender' ) );
			self::checkbox( 'sitemap_precache', __( 'Pre-cache new URLs so the first bot visit is already rendered', 'renderit-prerender' ) );
			echo '<p class="rdt-muted">' . esc_html__( 'Pages whose last-modified date has not changed are skipped and cost nothing.', 'renderit-prerender' ) . '</p>';
			echo '<p><button class="rdt-btn2" type="submit">' . esc_html__( 'Save', 'renderit-prerender' ) . '</button></p></form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'renderit_sitemap_sync' );
		echo '<input type="hidden" name="action" value="renderit_sitemap_sync"><button class="rdt-btn2" type="submit">' . esc_html__( 'Sync now', 'renderit-prerender' ) . '</button></form>';
		self::card_close();
	}

	/**
	 * Front-end setup and bot test.
	 *
	 * @param bool $full Full tab.
	 */
	private static function card_setup( $full ) {
		self::card_open( __( 'Front-end setup', 'renderit-prerender' ), __( 'Bot test', 'renderit-prerender' ) );
		echo '<p>' . esc_html__( 'Your front end needs a small middleware or server rule that sends bot traffic to Renderit. Copy the snippet for your host from the Renderit dashboard, then run the bot test.', 'renderit-prerender' ) . '</p>';
		if ( $full ) {
			echo '<p><label for="rdt-key-full">' . esc_html__( 'Use this API key in your middleware snippet', 'renderit-prerender' ) . '</label><input id="rdt-key-full" class="rdt-field" type="text" readonly value="' . esc_attr( Renderit_Settings::get( 'api_key' ) ) . '" data-renderit-select></p>';
			echo '<p class="rdt-muted">' . esc_html__( 'Renderit keeps a separate cache for each API key. When the plugin and your middleware use the same key, every publish refreshes the exact page crawlers receive.', 'renderit-prerender' ) . '</p>';
		}
		echo '<p><a href="' . esc_url( RENDERIT_APP_URL . '/app/#integration' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get your integration snippet ↗', 'renderit-prerender' ) . '</a></p>';
		echo '<div class="rdt-row"><label class="screen-reader-text" for="rdt-test-url">' . esc_html__( 'Page to test', 'renderit-prerender' ) . '</label><input id="rdt-test-url" class="rdt-field" type="url" value="' . esc_attr( Renderit_Settings::frontend_base() . '/' ) . '"><button type="button" class="rdt-btn" data-renderit-bot-test>' . esc_html__( 'Run bot test', 'renderit-prerender' ) . '</button></div>';
		echo '<div class="rdt-result" aria-live="polite" id="rdt-bot-result"></div>';
		if ( $full ) {
			echo '<p class="rdt-muted">' . esc_html__( 'Stuck? Book a guided setup call, or have Renderit set it up for you.', 'renderit-prerender' ) . ' <a href="' . esc_url( RENDERIT_APP_URL . '/services.html?source=wp-plugin' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get setup help ↗', 'renderit-prerender' ) . '</a></p>';
		}
		self::card_close();
	}

	/**
	 * Migration check.
	 *
	 * @param bool $full Full tab.
	 */
	private static function card_migration( $full ) {
		self::card_open( __( 'Moving more of your site to React?', 'renderit-prerender' ), __( 'Migration check', 'renderit-prerender' ), 'rdt-card--gold' );
		echo '<p>' . esc_html__( 'See what Googlebot sees before you switch. Compare a WordPress page with its new JavaScript version: word count, title, meta description, headings and links.', 'renderit-prerender' ) . '</p>';
		echo '<p><label for="rdt-cmp-a">' . esc_html__( 'Current WordPress page', 'renderit-prerender' ) . '</label><input id="rdt-cmp-a" class="rdt-field" type="url" value="' . esc_attr( home_url( '/' ) ) . '"></p>';
		echo '<p><label for="rdt-cmp-b">' . esc_html__( 'New front-end page', 'renderit-prerender' ) . '</label><input id="rdt-cmp-b" class="rdt-field" type="url" value="' . esc_attr( Renderit_Settings::frontend_base() . '/' ) . '"></p>';
		echo '<p><button type="button" class="rdt-btn" data-renderit-compare>' . esc_html__( 'Compare what bots see', 'renderit-prerender' ) . '</button></p>';
		echo '<div class="rdt-result" aria-live="polite" id="rdt-cmp-result"></div>';
		if ( $full ) {
			echo '<p class="rdt-muted">' . esc_html__( 'Before migrating, also keep every old URL working (redirects) and carry over titles, descriptions and schema from your SEO plugin.', 'renderit-prerender' ) . '</p>';
		}
		self::card_close();
	}

	/**
	 * Footer: opt-in badge and disclosure.
	 */
	private static function footer() {
		echo '<div class="rdt-footer">';
		self::form_open( 'overview', array( 'badge_optin' ) );
		echo '<label class="rdt-check"><input type="checkbox" name="renderit[badge_optin]" value="1" data-renderit-autosubmit' . checked( (bool) Renderit_Settings::get( 'badge_optin' ), true, false ) . '> <span>' . esc_html__( 'I\'d like to show a small "Prerendered by Renderit" link on my site (optional)', 'renderit-prerender' ) . '</span></label>';
		echo '<noscript><button class="button" type="submit">' . esc_html__( 'Save', 'renderit-prerender' ) . '</button></noscript></form>';
		if ( Renderit_Settings::get( 'badge_optin' ) ) {
			$snippet = '<a href="https://renderit.now/?ref=badge" rel="noopener">Prerendered by Renderit</a>';
			echo '<p class="rdt-muted">' . esc_html__( 'Thank you! Paste this into your front end\'s footer:', 'renderit-prerender' ) . '</p><code class="rdt-snippet">' . esc_html( $snippet ) . '</code>';
		}
		echo '<p class="rdt-muted">' . esc_html__( 'This plugin sends page URLs from this site to renderit.now for prerendering.', 'renderit-prerender' ) . ' <a href="' . esc_url( RENDERIT_APP_URL . '/terms.html' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Terms', 'renderit-prerender' ) . '</a> · <a href="' . esc_url( RENDERIT_APP_URL . '/privacy.html' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy', 'renderit-prerender' ) . '</a></p>';
		echo '</div>';
	}
}
