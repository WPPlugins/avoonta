<?php
/**
 * Gravity Forms.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gravity Forms integration (gform_after_submission). Multi-part fields
 * (name, address) can be mapped part by part ("1.3" is the first name).
 */
class Avoonta_Integration_Gravity extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'checkbox', 'consent' );

	/** {@inheritDoc} */
	public function id() {
		return 'gravity';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Gravity Forms';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return class_exists( 'GFAPI' );
	}

	/** {@inheritDoc} */
	public function register() {
		add_action( 'gform_after_submission', array( $this, 'on_submit' ), 10, 2 );
	}

	/**
	 * Submission hook.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 */
	public function on_submit( $entry, $form ) {
		if ( ! is_array( $entry ) || ! is_array( $form ) || ( isset( $entry['status'] ) && 'spam' === $entry['status'] ) ) {
			return;
		}
		$values = array();
		foreach ( (array) self::prop( $form, 'fields' ) as $field ) {
			$id     = (string) self::prop( $field, 'id' );
			$type   = (string) self::prop( $field, 'type' );
			$inputs = self::prop( $field, 'inputs' );
			if ( is_array( $inputs ) && $inputs ) {
				$parts = array();
				foreach ( $inputs as $input ) {
					$key            = (string) self::prop( $input, 'id' );
					$values[ $key ] = isset( $entry[ $key ] ) ? $entry[ $key ] : '';
					if ( '' !== $values[ $key ] ) {
						$parts[] = $values[ $key ];
					}
				}
				// A consent field stores "1" in its first input when ticked.
				$values[ $id ] = 'consent' === $type ? ( isset( $entry[ $id . '.1' ] ) ? $entry[ $id . '.1' ] : '' ) : $parts;
			} else {
				$values[ $id ] = isset( $entry[ $id ] ) ? $entry[ $id ] : '';
			}
		}
		$this->capture(
			self::prop( $form, 'id' ),
			(string) self::prop( $form, 'title' ),
			$values,
			isset( $entry['id'] ) ? $entry['id'] : '',
			isset( $entry['source_url'] ) ? (string) $entry['source_url'] : ''
		);
	}

	/** {@inheritDoc} */
	public function forms() {
		$out = array();
		foreach ( (array) GFAPI::get_forms() as $form ) {
			$fields = array();
			foreach ( (array) self::prop( $form, 'fields' ) as $field ) {
				$id    = (string) self::prop( $field, 'id' );
				$type  = (string) self::prop( $field, 'type' );
				$label = (string) self::prop( $field, 'label' );
				if ( in_array( $type, array( 'html', 'section', 'page', 'captcha' ), true ) ) {
					continue;
				}
				$fields[ $id ] = array(
					'label' => '' !== $label ? $label : $type . ' #' . $id,
					'type'  => $type,
				);
				$inputs        = self::prop( $field, 'inputs' );
				if ( is_array( $inputs ) && in_array( $type, array( 'name', 'address' ), true ) ) {
					foreach ( $inputs as $input ) {
						if ( self::prop( $input, 'isHidden' ) ) {
							continue;
						}
						$fields[ (string) self::prop( $input, 'id' ) ] = array(
							'label' => $label . ' (' . (string) self::prop( $input, 'label' ) . ')',
							'type'  => 'part',
						);
					}
				}
			}
			$out[ (string) self::prop( $form, 'id' ) ] = array(
				'title'  => (string) self::prop( $form, 'title' ),
				'fields' => $fields,
			);
		}
		return $out;
	}
}
