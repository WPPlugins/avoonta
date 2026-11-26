<?php
/**
 * Turns one form submission into a queued lead. Consent is checked first:
 * a submission whose consent box was not ticked is never sent.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Submission handler shared by every integration.
 */
final class Avoonta_Capture {

	/**
	 * Keys already queued in this request (a form plugin can fire its hook
	 * twice).
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * Handles one submission. Never throws and never blocks on the network.
	 *
	 * @param string $integration Integration id.
	 * @param string $form_id     Form id.
	 * @param string $form_title  Form name.
	 * @param array  $values      Submitted values keyed by field key.
	 * @param string $entry_id    Entry id, or "".
	 * @param string $page_url    Page the form was on, or "".
	 */
	public static function handle( $integration, $form_id, $form_title, array $values, $entry_id = '', $page_url = '' ) {
		$form_key = $integration . ':' . $form_id;
		$map      = Avoonta_Settings::form( $form_key );
		if ( empty( $map['enabled'] ) ) {
			return;
		}

		$value = static function ( $field ) use ( $values ) {
			return ( '' !== $field && isset( $values[ $field ] ) ) ? $values[ $field ] : null;
		};

		$phone = Avoonta_Core::normalize_phone( $value( $map['phone'] ) );
		$base  = array(
			'source'       => Avoonta_Core::truncate( $integration, 32 ),
			'form_id'      => Avoonta_Core::truncate( (string) $form_id, 64 ),
			'form_title'   => Avoonta_Core::truncate( sanitize_text_field( (string) $form_title ), 191 ),
			'phone_masked' => Avoonta_Core::mask_phone( $phone ),
		);

		// Compliance: no consent field mapped, or the box not ticked: never sent.
		$mapped = '' !== $map['consent'] && '' !== trim( (string) $map['consent_text'] );
		if ( ! $mapped || ! Avoonta_Core::consent_given( $value( $map['consent'] ) ) ) {
			Avoonta_Log::insert(
				array_merge(
					$base,
					array(
						'status' => 'skipped',
						'error'  => $mapped ? 'consent_not_given: the consent box was not ticked' : 'consent_not_mapped: map the consent checkbox and wording in the plugin settings',
					)
				)
			);
			return;
		}
		if ( '' === $phone ) {
			Avoonta_Log::insert(
				array_merge(
					$base,
					array(
						'status' => 'skipped',
						'error'  => 'no_phone: the phone field was empty',
					)
				)
			);
			return;
		}
		if ( ! Avoonta_Settings::is_connected() ) {
			Avoonta_Log::insert(
				array_merge(
					$base,
					array(
						'status' => 'skipped',
						'error'  => 'not_connected: add an API key or trigger link on the plugin settings page',
					)
				)
			);
			return;
		}

		$now          = time();
		$lead         = array(
			'phone'      => $phone,
			'first_name' => sanitize_text_field( Avoonta_Core::value_to_string( $value( $map['first_name'] ) ) ),
			'last_name'  => sanitize_text_field( Avoonta_Core::value_to_string( $value( $map['last_name'] ) ) ),
			'email'      => sanitize_text_field( Avoonta_Core::value_to_string( $value( $map['email'] ) ) ),
			'notes'      => sanitize_textarea_field( Avoonta_Core::value_to_string( $value( $map['notes'] ) ) ),
		);
		$consented_at = Avoonta_Core::iso8601( $now );
		$idem         = Avoonta_Core::idempotency_key( home_url(), $integration, $form_id, $entry_id, Avoonta_Core::submission_hash( $values ), $now );
		if ( isset( self::$seen[ $idem ] ) ) {
			return;
		}
		self::$seen[ $idem ] = true;

		if ( 'trigger' === Avoonta_Settings::mode() ) {
			$job = array(
				'mode' => 'trigger',
				'body' => Avoonta_Core::build_trigger_body( $lead, $consented_at ),
			);
		} else {
			$settings = Avoonta_Settings::all();
			$agent    = '' !== $map['agent_id'] ? $map['agent_id'] : $settings['default_agent'];
			if ( '' === $agent ) {
				Avoonta_Log::insert(
					array_merge(
						$base,
						array(
							'status' => 'skipped',
							'error'  => 'no_agent: choose an agent for this form or a default agent',
						)
					)
				);
				return;
			}
			$page   = '' !== $page_url ? esc_url_raw( $page_url ) : '';
			$source = Avoonta_Core::consent_source( $page, $form_title, $map['consent_text'] );
			$ext    = ( '' !== (string) $entry_id && '0' !== (string) $entry_id ) ? 'wp:' . $integration . ':' . $form_id . ':' . $entry_id : '';
			$job    = array(
				'mode' => 'api',
				'body' => Avoonta_Core::build_order_body( $lead, $agent, $consented_at, $source, $ext ),
			);
		}

		$log_id = Avoonta_Log::insert(
			array_merge(
				$base,
				array(
					'status'   => 'queued',
					'idem_key' => $idem,
					'payload'  => wp_json_encode( $job ),
				)
			)
		);
		if ( $log_id ) {
			Avoonta_Queue::enqueue( $log_id );
		}
	}
}
