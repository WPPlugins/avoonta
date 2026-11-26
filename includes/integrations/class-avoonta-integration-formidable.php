<?php
/**
 * Formidable Forms.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formidable Forms integration (frm_after_create_entry). Field keys are the
 * numeric field ids.
 */
class Avoonta_Integration_Formidable extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'checkbox', 'toggle' );

	/** {@inheritDoc} */
	public function id() {
		return 'formidable';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Formidable Forms';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return class_exists( 'FrmForm' ) && class_exists( 'FrmEntry' ) && class_exists( 'FrmField' );
	}

	/** {@inheritDoc} */
	public function register() {
		add_action( 'frm_after_create_entry', array( $this, 'on_submit' ), 30, 2 );
	}

	/**
	 * Submission hook.
	 *
	 * @param int $entry_id Entry id.
	 * @param int $form_id  Form id.
	 */
	public function on_submit( $entry_id, $form_id ) {
		$entry = FrmEntry::getOne( $entry_id, true );
		if ( ! $entry ) {
			return;
		}
		$values = array();
		foreach ( isset( $entry->metas ) ? (array) $entry->metas : array() as $field_id => $value ) {
			$values[ (string) $field_id ] = $value;
		}
		$form = FrmForm::getOne( $form_id );
		$this->capture( $form_id, $form ? (string) $form->name : '', $values, $entry_id );
	}

	/** {@inheritDoc} */
	public function forms() {
		$out   = array();
		$forms = FrmForm::getAll(
			array(
				'is_template' => 0,
				'status'      => 'published',
			),
			'name'
		);
		foreach ( (array) $forms as $form ) {
			$fields = array();
			foreach ( (array) FrmField::get_all_for_form( $form->id ) as $field ) {
				if ( in_array( $field->type, array( 'submit', 'html', 'divider', 'break', 'end_divider', 'captcha' ), true ) ) {
					continue;
				}
				$fields[ (string) $field->id ] = array(
					'label' => '' !== (string) $field->name ? (string) $field->name : (string) $field->field_key,
					'type'  => (string) $field->type,
				);
			}
			$out[ (string) $form->id ] = array(
				'title'  => (string) $form->name,
				'fields' => $fields,
			);
		}
		return $out;
	}
}
