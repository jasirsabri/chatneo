<?php
/**
 * Clears page caches after ChatNeo settings or routes change.
 *
 * The widget's settings and routes are printed into every page's HTML, so
 * a page-caching plugin keeps serving the old widget until its cache is
 * cleared. After a save we call the public purge API of the common caching
 * plugins we can detect, then tell the admin what was cleared — or, if
 * nothing was detected, remind them to clear their cache by hand.
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Cache {

	const NOTICE_TRANSIENT = 'wcw_cache_notice_';

	/** @var string[]|null Caches cleared during this request, if a purge ran. */
	private static $last = null;

	public function __construct() {
		foreach ( array( WCW_Settings::OPTION_KEY, WCW_Routes::OPTION_KEY ) as $option ) {
			add_action( 'update_option_' . $option, array( $this, 'on_change' ) );
			add_action( 'add_option_' . $option, array( $this, 'on_change' ) );
		}
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
	}

	/**
	 * Purge once per request, however many options changed.
	 */
	public function on_change() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		$cleared    = self::purge();
		self::$last = $cleared;
		set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $cleared, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * For screens that save over REST: what this request's save cleared,
	 * worded for the admin, or '' if nothing was saved. Shown there and
	 * then, so the one-time notice on the next page load is dropped.
	 */
	public static function take_message() {
		if ( null === self::$last ) {
			return '';
		}
		delete_transient( self::NOTICE_TRANSIENT . get_current_user_id() );
		if ( ! empty( self::$last ) ) {
			/* translators: %s: comma-separated list of caching plugins */
			return sprintf( __( 'Page cache cleared (%s), so visitors see the change straight away.', 'whatomate-chat-widget' ), implode( ', ', self::$last ) );
		}
		return __( 'If your site uses a caching or optimisation plugin (for example Seraphinite Accelerator), clear its cache now. Until you do, visitors may keep seeing the old widget.', 'whatomate-chat-widget' );
	}

	/**
	 * Call every caching plugin's purge API we can detect.
	 *
	 * @return string[] Names of the caches that were cleared.
	 */
	public static function purge() {
		$cleared = array();

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$cleared[] = 'WP Rocket';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$cleared[] = 'W3 Total Cache';
		}
		if ( defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_all' );
			$cleared[] = 'LiteSpeed Cache';
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$cleared[] = 'WP Super Cache';
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			$cleared[] = 'SiteGround Optimizer';
		}
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
			$cleared[] = 'Autoptimize';
		}

		/**
		 * Lets a site clear any other cache when ChatNeo's settings or routes
		 * change. Add the cache's name to the array to have it reported to
		 * the admin as cleared.
		 *
		 * @param string[] $cleared Names of the caches already cleared.
		 */
		return (array) apply_filters( 'wcw_purge_page_cache', $cleared );
	}

	/**
	 * After a save, say which caches were cleared, or remind the admin to
	 * clear theirs. Shown once, on ChatNeo's own screens only.
	 */
	public function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'wcw-' ) ) {
			return;
		}

		$key     = self::NOTICE_TRANSIENT . get_current_user_id();
		$cleared = get_transient( $key );
		if ( false === $cleared ) {
			return;
		}
		delete_transient( $key );

		if ( ! empty( $cleared ) ) {
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				/* translators: %s: comma-separated list of caching plugins */
				esc_html( sprintf( __( 'Page cache cleared (%s), so visitors see the change straight away.', 'whatomate-chat-widget' ), implode( ', ', $cleared ) ) )
			);
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'If your site uses a caching or optimisation plugin (for example Seraphinite Accelerator), clear its cache now. Until you do, visitors may keep seeing the old widget.', 'whatomate-chat-widget' )
		);
	}
}
