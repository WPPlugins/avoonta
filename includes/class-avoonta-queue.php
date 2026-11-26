<?php
/**
 * Sends leads in the background so a form submission never waits for, or
 * fails because of, the API. Uses Action Scheduler when a plugin ships it
 * (WooCommerce, WPForms and others do), else WP-Cron.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background send queue.
 */
final class Avoonta_Queue {

	const HOOK  = 'avoonta_send';
	const GROUP = 'avoonta';

	/**
	 * Whether this request queued something (then WP-Cron is nudged at
	 * shutdown so the call starts in seconds, not on the next visit).
	 *
	 * @var bool
	 */
	private static $queued = false;

	/**
	 * Hooks the worker.
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'kick' ) );
	}

	/**
	 * Whether Action Scheduler is loaded.
	 *
	 * @return bool
	 */
	private static function has_action_scheduler() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_enqueue_async_action' );
	}

	/**
	 * Schedules a send of one log row.
	 *
	 * @param int $log_id  Row id.
	 * @param int $attempt Tries made so far (makes each scheduled event unique).
	 * @param int $delay   Seconds to wait.
	 */
	public static function enqueue( $log_id, $attempt = 0, $delay = 0 ) {
		$args = array( (int) $log_id, (int) $attempt );
		if ( self::has_action_scheduler() ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
			} else {
				as_enqueue_async_action( self::HOOK, $args, self::GROUP );
			}
		} else {
			wp_schedule_single_event( time() + max( 0, (int) $delay ), self::HOOK, $args );
		}
		if ( 0 === $delay ) {
			self::$queued = true;
		}
	}

	/**
	 * At the end of a request that queued a lead, asks WP-Cron to run now
	 * (a non-blocking request to wp-cron.php). Skipped when the site turned
	 * WP-Cron off and runs it from a real cron job.
	 */
	public static function kick() {
		if ( ! self::$queued || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			return;
		}
		self::$queued = false;
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Sends one queued lead. Called by WP-Cron or Action Scheduler.
	 *
	 * @param int $log_id  Row id.
	 * @param int $attempt Unused; keeps scheduled events unique.
	 */
	public static function run( $log_id, $attempt = 0 ) {
		unset( $attempt );
		$row = Avoonta_Log::get( (int) $log_id );
		if ( ! $row || ! Avoonta_Log::claim( (int) $log_id, array( 'queued', 'retrying' ) ) ) {
			return;
		}
		$job   = json_decode( (string) $row['payload'], true );
		$tries = (int) $row['attempts'] + 1;
		if ( ! is_array( $job ) || empty( $job['body'] ) || ! is_array( $job['body'] ) ) {
			Avoonta_Log::update(
				(int) $log_id,
				array(
					'status'   => 'failed',
					'attempts' => $tries,
					'error'    => 'missing_payload',
					'payload'  => null,
				)
			);
			return;
		}

		if ( isset( $job['mode'] ) && 'trigger' === $job['mode'] ) {
			$res = Avoonta_Api::post_trigger( $job['body'] );
		} else {
			$res = Avoonta_Api::create_order( $job['body'], (string) $row['idem_key'] );
		}
		$c = Avoonta_Core::classify_response( $res['code'], $res['body'], $res['retry_after'], $tries, $res['error'] );

		$fields = array(
			'attempts'  => $tries,
			'http_code' => (int) $res['code'],
			'error'     => $c['error'],
		);
		if ( 'sent' === $c['state'] ) {
			$fields['status']   = 'sent';
			$fields['order_id'] = $c['order_id'];
			$fields['is_test']  = $c['test'] ? 1 : 0;
			$fields['payload']  = null;
		} elseif ( 'retry' === $c['state'] ) {
			$fields['status'] = 'retrying';
		} else {
			$fields['status']  = 'failed';
			$fields['payload'] = null;
		}
		Avoonta_Log::update( (int) $log_id, $fields );

		if ( 'retry' === $c['state'] ) {
			self::enqueue( (int) $log_id, $tries, $c['delay'] );
		}
	}

	/**
	 * Removes every pending send (deactivation and uninstall).
	 */
	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
		wp_unschedule_hook( self::HOOK );
	}
}
