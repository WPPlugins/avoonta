<?php
/**
 * Pure helpers: phone normalisation, consent check, request bodies,
 * idempotency keys and response handling. No WordPress calls here, so the
 * PHPUnit tests can run them without WordPress.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure helpers shared by the capture, queue and admin code.
 */
final class Avoonta_Core {

	const DEFAULT_API_BASE = 'https://api.avoonta.com';

	/** Total tries per lead, including the first. */
	const MAX_ATTEMPTS = 5;

	/** Rows kept in the activity log. */
	const LOG_LIMIT = 200;

	/**
	 * A phone number as the API wants it. "+" numbers keep their digits; a
	 * plain US 10-digit number, or 11 digits starting with 1, becomes
	 * +1XXXXXXXXXX. Anything else is passed on trimmed, and the API explains
	 * what is wrong (same rule as the Zapier and Make apps).
	 *
	 * @param mixed $raw Phone as typed.
	 * @return string
	 */
	public static function normalize_phone( $raw ) {
		$s      = trim( self::value_to_string( $raw ) );
		$digits = preg_replace( '/[\s().\-]/', '', $s );
		if ( preg_match( '/^\+\d+$/', $digits ) ) {
			return $digits;
		}
		if ( preg_match( '/^\d{10}$/', $digits ) ) {
			return '+1' . $digits;
		}
		if ( preg_match( '/^1\d{10}$/', $digits ) ) {
			return '+' . $digits;
		}
		return $s;
	}

	/**
	 * True only when a consent checkbox was ticked. Form plugins report a
	 * ticked box as "1", "on", "yes", "true", the choice label, or a list of
	 * labels; an unticked box as "", "0", "off", "no", "false", "unchecked"
	 * or an empty list. Anything unknown that is empty counts as not ticked.
	 *
	 * @param mixed $value Submitted value of the consent field.
	 * @return bool
	 */
	public static function consent_given( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 != $value; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::consent_given( $item ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$v = strtolower( trim( $value ) );
		if ( '' === $v ) {
			return false;
		}
		return ! in_array( $v, array( '0', 'no', 'false', 'off', 'unchecked', 'not checked', 'n' ), true );
	}

	/**
	 * Any submitted value as one line of text. Lists are joined with ", ".
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function value_to_string( $value ) {
		if ( null === $value || is_bool( $value ) ) {
			return '';
		}
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				$item = trim( self::value_to_string( $item ) );
				if ( '' !== $item ) {
					$parts[] = $item;
				}
			}
			return implode( ', ', $parts );
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return '';
	}

	/**
	 * Cuts a string to $max characters without breaking a UTF-8 character.
	 *
	 * @param string $s   Text.
	 * @param int    $max Maximum characters.
	 * @return string
	 */
	public static function truncate( $s, $max ) {
		$s = (string) $s;
		if ( preg_match( '/^.{0,' . (int) $max . '}/us', $s, $m ) ) {
			return $m[0];
		}
		return substr( $s, 0, $max );
	}

	/**
	 * "live", "test" or "" for an API key, from its prefix.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function key_mode( $key ) {
		$key = (string) $key;
		if ( 0 === strpos( $key, 'av_live_' ) ) {
			return 'live';
		}
		if ( 0 === strpos( $key, 'av_test_' ) ) {
			return 'test';
		}
		return '';
	}

	/**
	 * Whether a string looks like an API key: av_live_ or av_test_ and 16 to
	 * 128 letters, digits, _ or -.
	 *
	 * @param string $key API key.
	 * @return bool
	 */
	public static function is_valid_api_key( $key ) {
		return 1 === preg_match( '/^av_(live|test)_[A-Za-z0-9_\-]{16,128}$/', (string) $key );
	}

	/**
	 * The key as shown in the settings: prefix, dots and the last 4.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function mask_key( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) < 12 ) {
			return $key ? '****' : '';
		}
		return substr( $key, 0, 8 ) . '****' . substr( $key, -4 );
	}

	/**
	 * A clean API base ("https://host") or "" when the value is not an https
	 * origin. No path, query, user info or port is allowed.
	 *
	 * @param string $url Base URL.
	 * @return string
	 */
	public static function sanitize_api_base( $url ) {
		$url = rtrim( trim( (string) $url ), '/' );
		if ( '' === $url ) {
			return self::DEFAULT_API_BASE;
		}
		if ( ! preg_match( '#^https://([a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+)$#i', $url, $m ) ) {
			return '';
		}
		return 'https://' . strtolower( $m[1] );
	}

	/**
	 * Host part of an API base.
	 *
	 * @param string $base API base.
	 * @return string
	 */
	public static function base_host( $base ) {
		$clean = self::sanitize_api_base( $base );
		return $clean ? substr( $clean, 8 ) : '';
	}

	/**
	 * Whether a URL is an https URL on the API host. Every request the plugin
	 * makes goes through this check.
	 *
	 * @param string $url  URL to call.
	 * @param string $base API base.
	 * @return bool
	 */
	public static function is_api_url( $url, $base ) {
		$host = self::base_host( $base );
		if ( '' === $host ) {
			return false;
		}
		$prefix = 'https://' . $host . '/';
		return 0 === strpos( (string) $url, $prefix ) && false === strpos( (string) $url, '@' );
	}

	/**
	 * Whether a URL is an agent trigger link:
	 * https://<host>/v1/hooks/lead/hk_<64 hex>. The host is the API host or,
	 * for a white-label agency, the agency's own domain (lead links are served
	 * there). No query string, port or user info, so a test link (?test=1)
	 * cannot be saved by mistake.
	 *
	 * @param string $url Trigger link.
	 * @return bool
	 */
	public static function is_valid_trigger_url( $url ) {
		$url = trim( (string) $url );
		if ( ! preg_match( '#^(https://[^/?\#@:]+)/v1/hooks/lead/hk_[0-9a-f]{64}$#', $url, $m ) ) {
			return false;
		}
		return '' !== self::sanitize_api_base( $m[1] );
	}

	/**
	 * The origin ("https://host") of a valid trigger link, or "". Sends to a
	 * trigger link may only go to this origin.
	 *
	 * @param string $url Trigger link.
	 * @return string
	 */
	public static function trigger_origin( $url ) {
		if ( ! self::is_valid_trigger_url( $url ) ) {
			return '';
		}
		$url = trim( (string) $url );
		return self::sanitize_api_base( substr( $url, 0, strpos( $url, '/v1/hooks/lead/' ) ) );
	}

	/**
	 * Whether a trigger link is on the default API host (false for an
	 * agency's own domain).
	 *
	 * @param string $url Trigger link.
	 * @return bool
	 */
	public static function is_default_host_trigger( $url ) {
		return self::DEFAULT_API_BASE === self::trigger_origin( $url );
	}

	/**
	 * The trigger link as shown in the settings (token hidden).
	 *
	 * @param string $url Trigger link.
	 * @return string
	 */
	public static function mask_trigger_url( $url ) {
		$url = (string) $url;
		if ( ! preg_match( '#^(.*/hk_)([0-9a-f]{4})[0-9a-f]+([0-9a-f]{4})$#', $url, $m ) ) {
			return $url ? '****' : '';
		}
		return $m[1] . $m[2] . '****' . $m[3];
	}

	/**
	 * A phone number with all but the last 4 digits hidden, for the log.
	 *
	 * @param string $phone Phone.
	 * @return string
	 */
	public static function mask_phone( $phone ) {
		$digits = preg_replace( '/\D/', '', (string) $phone );
		if ( strlen( $digits ) < 4 ) {
			return $digits ? '****' : '';
		}
		$plus = ( 0 === strpos( trim( (string) $phone ), '+' ) ) ? '+' : '';
		return $plus . str_repeat( '*', max( 0, strlen( $digits ) - 4 ) ) . substr( $digits, -4 );
	}

	/**
	 * ISO 8601 UTC time ("2026-10-14T09:00:00Z").
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	public static function iso8601( $timestamp ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp );
	}

	/**
	 * Where and how the lead agreed, kept with the order as its consent
	 * source: the page URL, the form and the exact consent wording.
	 *
	 * @param string $page_url     Page the form was on.
	 * @param string $form_title   Form name.
	 * @param string $consent_text Consent wording shown next to the checkbox.
	 * @return string
	 */
	public static function consent_source( $page_url, $form_title, $consent_text ) {
		$parts   = array();
		$page    = trim( (string) $page_url );
		$parts[] = '' !== $page ? $page : 'WordPress form';
		if ( '' !== trim( (string) $form_title ) ) {
			$parts[] = 'form: ' . trim( (string) $form_title );
		}
		$parts[] = 'checkbox ticked: "' . trim( preg_replace( '/\s+/', ' ', (string) $consent_text ) ) . '"';
		return self::truncate( implode( ' | ', $parts ), 2000 );
	}

	/**
	 * The lead fields both bodies share, trimmed, empty ones left out.
	 *
	 * @param array $lead phone, first_name, last_name, email, notes.
	 * @return array
	 */
	private static function lead_fields( array $lead ) {
		$out    = array();
		$limits = array(
			'first_name' => 200,
			'last_name'  => 200,
			'email'      => 200,
		);
		foreach ( $limits as $key => $max ) {
			$v = trim( self::value_to_string( isset( $lead[ $key ] ) ? $lead[ $key ] : '' ) );
			if ( '' !== $v ) {
				$out[ $key ] = self::truncate( $v, $max );
			}
		}
		return $out;
	}

	/**
	 * The POST /v1/orders body.
	 *
	 * @param array  $lead         phone (normalised), first_name, last_name, email, notes.
	 * @param string $agent_id     Agent id (agt_...).
	 * @param string $consented_at ISO 8601 submission time.
	 * @param string $source       Consent source.
	 * @param string $external_ref Your reference, or "".
	 * @return array
	 */
	public static function build_order_body( array $lead, $agent_id, $consented_at, $source, $external_ref = '' ) {
		$body_lead = array_merge(
			array( 'phone' => (string) $lead['phone'] ),
			self::lead_fields( $lead )
		);
		$notes     = trim( self::value_to_string( isset( $lead['notes'] ) ? $lead['notes'] : '' ) );
		if ( '' !== $notes ) {
			$body_lead['custom_context'] = self::truncate( $notes, 2000 );
		}
		$body         = array(
			'agent_id' => trim( (string) $agent_id ),
			'lead'     => $body_lead,
			'consent'  => array(
				'opt_in_confirmed' => true,
				'consented_at'     => (string) $consented_at,
				'source'           => self::truncate( (string) $source, 2000 ),
			),
		);
		$external_ref = trim( (string) $external_ref );
		if ( '' !== $external_ref ) {
			$body['external_reference_id'] = self::truncate( $external_ref, 200 );
		}
		return $body;
	}

	/**
	 * The body for an agent trigger link. The link holds the agent and the
	 * owner's consent attestation; field names follow the trigger link docs.
	 *
	 * @param array  $lead         phone (normalised), first_name, last_name, email, notes.
	 * @param string $consented_at ISO 8601 submission time.
	 * @return array
	 */
	public static function build_trigger_body( array $lead, $consented_at ) {
		$body  = array_merge( array( 'phone' => (string) $lead['phone'] ), self::lead_fields( $lead ) );
		$notes = trim( self::value_to_string( isset( $lead['notes'] ) ? $lead['notes'] : '' ) );
		if ( '' !== $notes ) {
			$body['notes'] = self::truncate( $notes, 2000 );
		}
		$body['consented_at'] = (string) $consented_at;
		return $body;
	}

	/**
	 * A stable hash of the submitted values (key order does not matter).
	 *
	 * @param array $values Submitted values.
	 * @return string
	 */
	public static function submission_hash( array $values ) {
		ksort( $values );
		return hash( 'sha256', (string) json_encode( $values ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure helper (no WordPress); the hash must never change.
	}

	/**
	 * The Idempotency-Key for one form entry. The same entry always gives the
	 * same key, so a retry (or a form plugin firing its hook twice) returns
	 * the first order and never calls the lead twice. Keys never expire on
	 * the API, so an entry without an id is scoped by its values and its
	 * submission time.
	 *
	 * @param string $site        Site URL (two sites on one workspace never collide).
	 * @param string $integration Integration id.
	 * @param string $form_id     Form id.
	 * @param string $entry_id    Entry id, or "".
	 * @param string $values_hash submission_hash() of the values.
	 * @param int    $submitted   Submission time.
	 * @return string
	 */
	public static function idempotency_key( $site, $integration, $form_id, $entry_id, $values_hash, $submitted ) {
		$entry_id = trim( (string) $entry_id );
		$scope    = ( '' !== $entry_id && '0' !== $entry_id )
			? 'entry:' . $entry_id
			: 'hash:' . $values_hash . ':' . (int) $submitted;
		$hash     = hash( 'sha256', (string) json_encode( array( (string) $site, (string) $integration, (string) $form_id, $scope ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure helper (no WordPress); the key must never change.
		return 'wp_' . substr( $hash, 0, 48 );
	}

	/**
	 * Seconds to wait before try number $attempt + 1.
	 *
	 * @param int $attempt Tries made so far (1 after the first).
	 * @return int
	 */
	public static function retry_delay( $attempt ) {
		$delays = array(
			1 => 60,
			2 => 300,
			3 => 900,
			4 => 3600,
		);
		return isset( $delays[ $attempt ] ) ? $delays[ $attempt ] : 3600;
	}

	/**
	 * What to do with an API answer.
	 *
	 * - 2xx with success: "sent" (order id and test flag kept).
	 * - No answer (network error, code 0), 408, 429 or 5xx: "retry" while
	 *   tries are left, with Retry-After honoured; then "failed".
	 * - Any other 4xx: "failed" at once (retrying cannot fix it).
	 *
	 * @param int        $code        HTTP status, 0 for a network error.
	 * @param array|null $body        Decoded JSON body.
	 * @param int        $retry_after Retry-After seconds, 0 if none.
	 * @param int        $attempt     Tries made, including this one.
	 * @param string     $net_error   Network error text, for code 0.
	 * @return array{state:string,delay:int,error:string,order_id:string,test:bool}
	 */
	public static function classify_response( $code, $body, $retry_after, $attempt, $net_error = '' ) {
		$code   = (int) $code;
		$body   = is_array( $body ) ? $body : array();
		$result = array(
			'state'    => 'failed',
			'delay'    => 0,
			'error'    => '',
			'order_id' => '',
			'test'     => false,
		);

		if ( $code >= 200 && $code < 300 && ( ! isset( $body['success'] ) || true === $body['success'] ) ) {
			$result['state']    = 'sent';
			$result['order_id'] = isset( $body['order_id'] ) && is_string( $body['order_id'] ) ? self::truncate( $body['order_id'], 64 ) : '';
			$result['test']     = ! empty( $body['test'] );
			return $result;
		}

		$code_text = isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : '';
		$message   = isset( $body['message'] ) && is_string( $body['message'] ) ? $body['message'] : '';
		if ( 0 === $code ) {
			$error = 'network_error' . ( '' !== $net_error ? ': ' . $net_error : '' );
		} elseif ( 401 === $code ) {
			$error = 'unauthorized: the API key was not accepted (revoked or mistyped).';
		} else {
			$error = ( '' !== $code_text ? $code_text : 'http_' . $code ) . ( '' !== $message ? ': ' . $message : '' );
		}
		$result['error'] = self::truncate( $error, 250 );

		$retryable = ( 0 === $code || 408 === $code || 429 === $code || $code >= 500 );
		if ( $retryable && $attempt < self::MAX_ATTEMPTS ) {
			$result['state'] = 'retry';
			$delay           = self::retry_delay( $attempt );
			if ( $retry_after > 0 ) {
				$delay = max( $delay, min( (int) $retry_after, 3600 ) );
			}
			$result['delay'] = $delay;
		}
		return $result;
	}
}
