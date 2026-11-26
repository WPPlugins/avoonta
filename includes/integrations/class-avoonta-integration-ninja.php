<?php
/**
 * Ninja Forms.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ninja Forms integration (ninja_forms_after_submission). Field keys are the
 * fields' "Field Key" in Ninja Forms.
 */
class Avoonta_Integration_Ninja extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'checkbox', 'listcheckbox' );

	/** {@inheritDoc} */
	public function id() {
		return 'ninja';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Ninja Forms';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return function_exists( 'Ninja_Forms' );
	}

	/** {@inheritDoc} */
	public function register() {
		add_action( 'ninja_forms_after_submission', array( $this, 'on_submit' ) );
	}

	/**
	 * Submission hook.
	 *
	 * @param array $form_data Submission data.
	 */
	public function on_submit( $form_data ) {
		if ( ! is_array( $form_data ) ) {
			return;
		}
		$values = array();
		foreach ( isset( $form_data['fields'] ) ? (array) $form_data['fields'] : array() as $field ) {
			if ( isset( $field['key'] ) ) {
				$values[ (string) $field['key'] ] = isset( $field['value'] ) ? $field['value'] : '';
			}
		}
		$entry_id = isset( $form_data['actions']['save']['sub_id'] ) ? $form_data['actions']['save']['sub_id'] : '';
		$title    = isset( $form_data['settings']['title'] ) ? (string) $form_data['settings']['title'] : '';
		$form_id  = isset( $form_data['form_id'] ) ? $form_data['form_id'] : '';
		$this->capture( $form_id, $title, $values, $entry_id );
	}

	/** {@inheritDoc} */
	public function forms() {
		$out = array();
		foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
			$id     = (string) $form->get_id();
			$fields = array();
			foreach ( (array) Ninja_Forms()->form( $id )->get_fields() as $field ) {
				$type = (string) $field->get_setting( 'type' );
				$key  = (string) $field->get_setting( 'key' );
				if ( '' === $key || in_array( $type, array( 'submit', 'html', 'hr', 'recaptcha', 'spam' ), true ) ) {
					continue;
				}
				$label          = (string) $field->get_setting( 'label' );
				$fields[ $key ] = array(
					'label' => '' !== $label ? $label : $key,
					'type'  => $type,
				);
			}
			$out[ $id ] = array(
				'title'  => (string) $form->get_setting( 'title' ),
				'fields' => $fields,
			);
		}
		return $out;
	}
}
