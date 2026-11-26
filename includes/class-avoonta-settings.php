<?php
/**
 * Stored settings. Secrets (the API key and the trigger link) live in their
 * own options with autoload off and are never printed in full.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings access.
 */
final class Avoonta_Settings {

	const OPT_SETTINGS = 'avoonta_settings';
	const OPT_API_KEY  = 'avoonta_api_key';
	const OPT_TRIGGER  = 'avoonta_trigger_url';
	const OPT_FORMS    = 'avoonta_forms';
	const AGENTS_CACHE = 'avoonta_agents';

	/**
	 * All general settings with defaults.
	 *
	 * @return array{mode:string,default_agent:string,api_base:string,brand_name:string}
	 */
	public static function all() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array_merge(
			array(
				'mode'          => 'api',
				'default_agent' => '',
				'api_base'      => Avoonta_Core::DEFAULT_API_BASE,
				'brand_name'    => '',
			),
			$saved
		);
	}

	/**
	 * Saves general settings (autoload off).
	 *
	 * @param array $values Values to merge.
	 */
	public static function save( array $values ) {
		update_option( self::OPT_SETTINGS, array_merge( self::all(), $values ), false );
	}

	/**
	 * "api" (API key) or "trigger" (trigger link).
	 *
	 * @return string
	 */
	public static function mode() {
		$s = self::all();
		return 'trigger' === $s['mode'] ? 'trigger' : 'api';
	}

	/**
	 * The API base, always a valid https origin.
	 *
	 * @return string
	 */
	public static function api_base() {
		$s     = self::all();
		$clean = Avoonta_Core::sanitize_api_base( $s['api_base'] );
		return $clean ? $clean : Avoonta_Core::DEFAULT_API_BASE;
	}

	/**
	 * The name shown in the WordPress admin (menu, page title). White-label
	 * agencies set their own; empty means the plugin's own name.
	 *
	 * @return string
	 */
	public static function brand_name() {
		$s    = self::all();
		$name = trim( sanitize_text_field( (string) $s['brand_name'] ) );
		return '' !== $name ? $name : __( 'Avoonta', 'avoonta' );
	}

	/**
	 * The saved API key, or "".
	 *
	 * @return string
	 */
	public static function api_key() {
		return (string) get_option( self::OPT_API_KEY, '' );
	}

	/**
	 * Saves (or clears) the API key with autoload off.
	 *
	 * @param string $key Key, or "" to remove it.
	 */
	public static function set_api_key( $key ) {
		if ( '' === $key ) {
			delete_option( self::OPT_API_KEY );
		} else {
			update_option( self::OPT_API_KEY, $key, false );
		}
		delete_transient( self::AGENTS_CACHE );
	}

	/**
	 * The saved trigger link, or "".
	 *
	 * @return string
	 */
	public static function trigger_url() {
		return (string) get_option( self::OPT_TRIGGER, '' );
	}

	/**
	 * Saves (or clears) the trigger link with autoload off.
	 *
	 * @param string $url Link, or "" to remove it.
	 */
	public static function set_trigger_url( $url ) {
		if ( '' === $url ) {
			delete_option( self::OPT_TRIGGER );
		} else {
			update_option( self::OPT_TRIGGER, $url, false );
		}
	}

	/**
	 * Whether the chosen connection method has its credential.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		if ( 'trigger' === self::mode() ) {
			return Avoonta_Core::is_valid_trigger_url( self::trigger_url() );
		}
		return '' !== self::api_key();
	}

	/**
	 * Every form mapping, keyed "<integration>:<form id>".
	 *
	 * @return array
	 */
	public static function forms() {
		$forms = get_option( self::OPT_FORMS, array() );
		return is_array( $forms ) ? $forms : array();
	}

	/**
	 * One form's mapping with defaults.
	 *
	 * @param string $form_key "<integration>:<form id>".
	 * @return array
	 */
	public static function form( $form_key ) {
		$forms = self::forms();
		$saved = isset( $forms[ $form_key ] ) && is_array( $forms[ $form_key ] ) ? $forms[ $form_key ] : array();
		return array_merge( self::form_defaults(), $saved );
	}

	/**
	 * An empty mapping.
	 *
	 * @return array
	 */
	public static function form_defaults() {
		return array(
			'enabled'      => false,
			'agent_id'     => '',
			'phone'        => '',
			'first_name'   => '',
			'last_name'    => '',
			'email'        => '',
			'notes'        => '',
			'consent'      => '',
			'consent_text' => '',
		);
	}

	/**
	 * Saves one form's mapping (autoload off).
	 *
	 * @param string $form_key "<integration>:<form id>".
	 * @param array  $mapping  Mapping.
	 */
	public static function save_form( $form_key, array $mapping ) {
		$forms              = self::forms();
		$forms[ $form_key ] = array_merge( self::form_defaults(), $mapping );
		update_option( self::OPT_FORMS, $forms, false );
	}

	/**
	 * Agents from GET /v1/agents, cached for 10 minutes.
	 *
	 * @param bool $refresh Ignore the cache.
	 * @return array{agents:array,error:string}
	 */
	public static function agents( $refresh = false ) {
		if ( 'api' !== self::mode() || '' === self::api_key() ) {
			return array(
				'agents' => array(),
				'error'  => '',
			);
		}
		$cached = $refresh ? false : get_transient( self::AGENTS_CACHE );
		if ( is_array( $cached ) ) {
			return array(
				'agents' => $cached,
				'error'  => '',
			);
		}
		if ( is_string( $cached ) && '' !== $cached ) {
			// A failed load is remembered for a minute, so each page view does not call the API again.
			return array(
				'agents' => array(),
				'error'  => $cached,
			);
		}
		$res = Avoonta_Api::agents();
		if ( 200 !== $res['code'] || ! isset( $res['body']['agents'] ) || ! is_array( $res['body']['agents'] ) ) {
			$error = Avoonta_Api::error_text( $res );
			set_transient( self::AGENTS_CACHE, $error, MINUTE_IN_SECONDS );
			return array(
				'agents' => array(),
				'error'  => $error,
			);
		}
		$agents = array();
		foreach ( $res['body']['agents'] as $agent ) {
			if ( ! is_array( $agent ) || empty( $agent['id'] ) ) {
				continue;
			}
			$agents[] = array(
				'id'     => sanitize_text_field( (string) $agent['id'] ),
				'name'   => isset( $agent['name'] ) ? sanitize_text_field( (string) $agent['name'] ) : '',
				'label'  => isset( $agent['label'] ) ? sanitize_text_field( (string) $agent['label'] ) : '',
				'active' => ! empty( $agent['is_active'] ) && empty( $agent['paused'] ),
			);
		}
		set_transient( self::AGENTS_CACHE, $agents, 10 * MINUTE_IN_SECONDS );
		return array(
			'agents' => $agents,
			'error'  => '',
		);
	}
}
