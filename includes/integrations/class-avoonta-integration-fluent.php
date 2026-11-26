<?php
/**
 * Fluent Forms.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fluent Forms integration. Version 5 and later fire
 * fluentform/submission_inserted; older versions fire
 * fluentform_submission_inserted. Field keys are the input names; parts of a
 * name field are "names.first_name".
 */
class Avoonta_Integration_Fluent extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'terms_and_condition', 'gdpr_agreement', 'input_checkbox' );

	/** {@inheritDoc} */
	public function id() {
		return 'fluent';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Fluent Forms';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' );
	}

	/** {@inheritDoc} */
	public function register() {
		if ( defined( 'FLUENTFORM_VERSION' ) && version_compare( FLUENTFORM_VERSION, '5.0.0', '<' ) ) {
			add_action( 'fluentform_submission_inserted', array( $this, 'on_submit' ), 10, 3 );
		} else {
			add_action( 'fluentform/submission_inserted', array( $this, 'on_submit' ), 10, 3 );
		}
	}

	/**
	 * Submission hook.
	 *
	 * @param int    $entry_id  Entry id.
	 * @param array  $form_data Submitted data keyed by input name.
	 * @param object $form      Form.
	 */
	public function on_submit( $entry_id, $form_data, $form ) {
		$values = array();
		foreach ( (array) $form_data as $key => $value ) {
			$key = (string) $key;
			if ( '' === $key || '_' === $key[0] ) {
				continue; // Nonces and internal fields.
			}
			$values[ $key ] = $value;
			if ( is_array( $value ) && ! self::is_list( $value ) ) {
				foreach ( $value as $sub => $sub_value ) {
					$values[ $key . '.' . $sub ] = $sub_value;
				}
			}
		}
		$this->capture( self::prop( $form, 'id' ), (string) self::prop( $form, 'title' ), $values, $entry_id );
	}

	/** {@inheritDoc} */
	public function forms() {
		global $wpdb;
		$table = $wpdb->prefix . 'fluentform_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- admin-only read of Fluent Forms' own table.
		$rows = $wpdb->get_results( "SELECT id, title, form_fields FROM {$table} ORDER BY id DESC LIMIT 200" );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$def    = json_decode( (string) $row->form_fields, true );
			$fields = array();
			if ( is_array( $def ) && isset( $def['fields'] ) && is_array( $def['fields'] ) ) {
				self::collect( $def['fields'], $fields );
			}
			$out[ (string) $row->id ] = array(
				'title'  => (string) $row->title,
				'fields' => $fields,
			);
		}
		return $out;
	}

	/**
	 * Adds every named input (and name-field parts) to $fields.
	 *
	 * @param array $items  Field definitions.
	 * @param array $fields Output.
	 */
	private static function collect( array $items, array &$fields ) {
		foreach ( $items as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( isset( $field['columns'] ) && is_array( $field['columns'] ) ) {
				foreach ( $field['columns'] as $column ) {
					if ( isset( $column['fields'] ) && is_array( $column['fields'] ) ) {
						self::collect( $column['fields'], $fields );
					}
				}
				continue;
			}
			$name = isset( $field['attributes']['name'] ) ? (string) $field['attributes']['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$type            = isset( $field['element'] ) ? (string) $field['element'] : '';
			$label           = self::label_of( $field, $name );
			$fields[ $name ] = array(
				'label' => $label,
				'type'  => $type,
			);
			if ( isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
				foreach ( $field['fields'] as $sub_key => $sub ) {
					if ( ! is_array( $sub ) || ( isset( $sub['settings']['visible'] ) && ! $sub['settings']['visible'] ) ) {
						continue;
					}
					$sub_name                          = isset( $sub['attributes']['name'] ) ? (string) $sub['attributes']['name'] : (string) $sub_key;
					$fields[ $name . '.' . $sub_name ] = array(
						'label' => $label . ' (' . self::label_of( $sub, $sub_name ) . ')',
						'type'  => 'part',
					);
				}
			}
		}
	}

	/**
	 * A field's label.
	 *
	 * @param array  $field    Field definition.
	 * @param string $fallback Fallback.
	 * @return string
	 */
	private static function label_of( array $field, $fallback ) {
		foreach ( array( 'label', 'admin_field_label' ) as $k ) {
			if ( ! empty( $field['settings'][ $k ] ) && is_string( $field['settings'][ $k ] ) ) {
				return wp_strip_all_tags( $field['settings'][ $k ] );
			}
		}
		if ( ! empty( $field['settings']['tnc_html'] ) && is_string( $field['settings']['tnc_html'] ) ) {
			return wp_strip_all_tags( $field['settings']['tnc_html'] );
		}
		return $fallback;
	}

	/**
	 * Whether an array is a plain list (0, 1, 2...).
	 *
	 * @param array $a Array.
	 * @return bool
	 */
	private static function is_list( array $a ) {
		if ( ! $a ) {
			return true;
		}
		return array_keys( $a ) === range( 0, count( $a ) - 1 );
	}
}
