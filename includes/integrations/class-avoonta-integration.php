<?php
/**
 * Base class for a form plugin integration.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One supported form plugin.
 */
abstract class Avoonta_Integration {

	/**
	 * Field types that can hold the consent checkbox.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'checkbox', 'acceptance' );

	/**
	 * Short id used in settings keys ("cf7", "wpforms", ...).
	 *
	 * @return string
	 */
	abstract public function id();

	/**
	 * Plugin name shown in the settings.
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * Whether the form plugin is active.
	 *
	 * @return bool
	 */
	abstract public function is_available();

	/**
	 * Adds the submission hook.
	 */
	abstract public function register();

	/**
	 * The site's forms and their fields.
	 *
	 * @return array<string, array{title:string, fields:array<string, array{label:string, type:string}>}>
	 */
	abstract public function forms();

	/**
	 * Whether a field type can be the consent checkbox.
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	public function is_consent_type( $type ) {
		return in_array( (string) $type, $this->consent_types, true );
	}

	/**
	 * Passes a submission on. Any error is swallowed so the form plugin
	 * always finishes its own work.
	 *
	 * @param string|int $form_id    Form id.
	 * @param string     $form_title Form name.
	 * @param array      $values     Values keyed by field key.
	 * @param string|int $entry_id   Entry id, or "".
	 * @param string     $page_url   Page URL, or "" to use the referring page.
	 */
	protected function capture( $form_id, $form_title, array $values, $entry_id = '', $page_url = '' ) {
		try {
			if ( '' === (string) $page_url ) {
				// A form posted to its own page has no "other" referer; the raw one is that page.
				$ref      = wp_get_referer();
				$ref      = $ref ? $ref : wp_get_raw_referer();
				$page_url = $ref ? $ref : '';
			}
			Avoonta_Capture::handle( $this->id(), (string) $form_id, (string) $form_title, $values, (string) $entry_id, (string) $page_url );
		} catch ( \Throwable $e ) {
			unset( $e ); // A lead problem must never break the visitor's form.
		}
	}

	/**
	 * A property of an object or array field definition.
	 *
	 * @param mixed  $item Field.
	 * @param string $key  Property.
	 * @return mixed
	 */
	protected static function prop( $item, $key ) {
		if ( is_array( $item ) ) {
			return isset( $item[ $key ] ) ? $item[ $key ] : null;
		}
		if ( is_object( $item ) ) {
			if ( $item instanceof ArrayAccess && isset( $item[ $key ] ) ) {
				return $item[ $key ];
			}
			return isset( $item->$key ) ? $item->$key : null;
		}
		return null;
	}
}
