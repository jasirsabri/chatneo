<?php
/**
 * Automatic retry of CRM sends that failed. Runs hourly on WP-Cron and
 * resends a few failed submissions per run, waiting longer before each
 * new try (1h, 2h, 4h, 8h after the previous one), up to MAX_ATTEMPTS
 * tries and only for conversations from the last MAX_AGE_DAYS days.
 * Older ones are left for a person to resend from Submissions.
 *
 * Switched off with Settings > "Try again automatically".
 *
 * @package Whatomate_Chat_Widget
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCW_Auto_Retry {

	const HOOK         = 'wcw_crm_auto_retry';
	const MAX_ATTEMPTS = 5;
	const MAX_AGE_DAYS = 7;

	/**
	 * Sends per run. Each can take up to 10s if the CRM is slow, and
	 * WP-Cron runs inside an ordinary page request, so keep it small.
	 */
	const BATCH = 5;

	/** Stop starting new sends after this many seconds in one run. */
	const TIME_BUDGET = 20;

	public function __construct() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'sync_schedule' ) );
	}

	public static function enabled( $settings = null ) {
		$settings = null === $settings ? WCW_Settings::get_settings() : $settings;
		return ! empty( $settings['crm_auto_retry'] );
	}

	/**
	 * Keep the hourly event in step with the setting.
	 */
	public static function sync_schedule() {
		$scheduled = wp_next_scheduled( self::HOOK );
		if ( self::enabled() && ! $scheduled ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		} elseif ( ! self::enabled() && $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Hours to wait after the previous try before trying again.
	 *
	 * @param int $attempts Tries so far.
	 */
	public static function wait_hours( $attempts ) {
		return $attempts < 1 ? 0 : (int) pow( 2, $attempts - 1 );
	}

	/**
	 * Whether a failed row is due for another automatic try now.
	 *
	 * @param object $row A wcw_submissions row.
	 * @param int    $now Current site-time timestamp.
	 */
	public static function is_due( $row, $now ) {
		$attempts = isset( $row->crm_attempts ) ? (int) $row->crm_attempts : 0;
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			return false;
		}
		if ( empty( $row->crm_last_attempt ) ) {
			return true;
		}
		return strtotime( $row->crm_last_attempt ) + self::wait_hours( $attempts ) * HOUR_IN_SECONDS <= $now;
	}

	/**
	 * One cron run. Returns what happened, for tests and debugging.
	 *
	 * @return array { tried, sent, skipped }
	 */
	public static function run() {
		$out = array( 'tried' => 0, 'sent' => 0, 'skipped' => 0 );
		$settings = WCW_Settings::get_settings();
		if ( ! self::enabled( $settings ) ) {
			return $out;
		}

		// Site time throughout, matching how created_at is stored.
		$now   = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$since = gmdate( 'Y-m-d H:i:s', $now - self::MAX_AGE_DAYS * DAY_IN_SECONDS );
		$start = microtime( true );

		foreach ( WCW_DB::get_auto_retry_candidates( self::MAX_ATTEMPTS, $since, self::BATCH * 4 ) as $row ) {
			if ( $out['tried'] >= self::BATCH || microtime( true ) - $start > self::TIME_BUDGET ) {
				break;
			}
			if ( ! self::is_due( $row, $now ) ) {
				continue;
			}
			if ( '' !== WCW_CRM::retry_blocker( $settings, $row ) ) {
				// e.g. the route's CRM was switched off. Not a try, but move
				// it to the back of the queue so it can't block the others.
				WCW_DB::upsert_submission( $row->id, array( 'crm_last_attempt' => current_time( 'mysql' ) ) );
				++$out['skipped'];
				continue;
			}
			$result = WCW_CRM::retry_submission( $row );
			++$out['tried'];
			if ( ! empty( $result['success'] ) ) {
				++$out['sent'];
			}
		}

		return $out;
	}
}
