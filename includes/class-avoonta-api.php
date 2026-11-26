<?php
/**
 * The only place the plugin talks to the network. Every request goes to the
 * API host (https://api.avoonta.com unless an agency set its own base) or,
 * for a trigger link, to that link's own host (a white-label agency's
 * domain), with short timeouts and no redirects.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP client for the public API.
 */
final class Avoonta_Api {

	/**
	 * Sends one request.
	 *
	 * @param string $method  GET or POST.
	 * @param string $url     Full URL on the API host.
	 * @param array  $body    JSON body for POST.
	 * @param array  $headers Extra headers.
	 * @param bool   $auth    Send the API key.
	 * @param string $origin  The only origin this request may go to ("" = the API base).
	 * @return array{code:int,body:array|null,retry_after:int,error:string,replayed:bool}
	 */
	private static function request( $method, $url, array $body = array(), array $headers = array(), $auth = true, $origin = '' ) {
		$out = array(
			'code'        => 0,
			'body'        => null,
			'retry_after' => 0,
			'error'       => '',
			'replayed'    => false,
		);
		if ( ! Avoonta_Core::is_api_url( $url, '' !== $origin ? $origin : Avoonta_Settings::api_base() ) ) {
			$out['error'] = 'blocked: not the API host';
			return $out;
		}

		$headers['Accept']     = 'application/json';
		$headers['User-Agent'] = 'avoonta-wordpress/' . AVOONTA_VERSION;
		if ( $auth ) {
			$key = Avoonta_Settings::api_key();
			if ( '' === $key ) {
				$out['error'] = 'not_connected: no API key saved';
				return $out;
			}
			$headers['Authorization'] = 'Bearer ' . $key;
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 'POST' === $method ? 10 : 8,
			'redirection' => 0,
			'headers'     => $headers,
		);
		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$response                        = wp_safe_remote_post( $url, $args );
		} else {
			$response = wp_safe_remote_get( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			$out['error'] = Avoonta_Core::truncate( $response->get_error_message(), 200 );
			return $out;
		}
		$out['code']        = (int) wp_remote_retrieve_response_code( $response );
		$decoded            = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$out['body']        = is_array( $decoded ) ? $decoded : null;
		$out['retry_after'] = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		$out['replayed']    = 'true' === strtolower( (string) wp_remote_retrieve_header( $response, 'idempotent-replayed' ) );
		return $out;
	}

	/**
	 * GET /v1/me: who the key belongs to.
	 *
	 * @return array
	 */
	public static function me() {
		return self::request( 'GET', Avoonta_Settings::api_base() . '/v1/me' );
	}

	/**
	 * GET /v1/agents: published agents.
	 *
	 * @return array
	 */
	public static function agents() {
		return self::request( 'GET', Avoonta_Settings::api_base() . '/v1/agents' );
	}

	/**
	 * POST /v1/orders with an Idempotency-Key.
	 *
	 * @param array  $body            Order body.
	 * @param string $idempotency_key Key.
	 * @return array
	 */
	public static function create_order( array $body, $idempotency_key ) {
		return self::request(
			'POST',
			Avoonta_Settings::api_base() . '/v1/orders',
			$body,
			array( 'Idempotency-Key' => $idempotency_key )
		);
	}

	/**
	 * POST to the saved agent trigger link (no API key).
	 *
	 * @param array $body Lead body.
	 * @return array
	 */
	public static function post_trigger( array $body ) {
		$url = Avoonta_Settings::trigger_url();
		if ( ! Avoonta_Core::is_valid_trigger_url( $url ) ) {
			return array(
				'code'        => 0,
				'body'        => null,
				'retry_after' => 0,
				'error'       => 'not_connected: no valid trigger link saved',
				'replayed'    => false,
			);
		}
		return self::request( 'POST', $url, $body, array(), false, Avoonta_Core::trigger_origin( $url ) );
	}

	/**
	 * A short, safe description of a failed request (no secrets).
	 *
	 * @param array $res Result of request().
	 * @return string
	 */
	public static function error_text( array $res ) {
		if ( 0 === $res['code'] ) {
			return '' !== $res['error'] ? $res['error'] : 'network_error';
		}
		$c = Avoonta_Core::classify_response( $res['code'], $res['body'], 0, Avoonta_Core::MAX_ATTEMPTS );
		return '' !== $c['error'] ? $c['error'] : 'http_' . $res['code'];
	}
}
