<?php
/**
 * WPForms (Lite and Pro).
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WPForms integration. wpforms_process_complete fires in Lite and Pro; Pro
 * passes the saved entry id, Lite passes 0 (the submission hash is used).
 */
class Avoonta_Integration_WPForms extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'checkbox', 'gdpr-checkbox' );

	/** {@inheritDoc} */
	public function id() {
		return 'wpforms';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'WPForms';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return function_exists( 'wpforms' );
	}

	/** {@inheritDoc} */
	public function register() {
		add_action( 'wpforms_process_complete', array( $this, 'on_submit' ), 10, 4 );
	}

	/**
	 * Submission hook.
	 *
	 * @param array $fields    Processed fields keyed by field id.
	 * @param array $entry     Raw entry.
	 * @param array $form_data Form settings and fields.
	 * @param int   $entry_id  Entry id (0 in Lite).
	 */
	public function on_submit( $fields, $entry, $form_data, $entry_id = 0 ) {
		unset( $entry );
		$values = array();
		foreach ( (array) $fields as $id => $field ) {
			$values[ (string) $id ] = isset( $field['value'] ) ? $field['value'] : '';
			if ( isset( $field['type'] ) && 'name' === $field['type'] ) {
				$values[ $id . '.first' ] = isset( $field['first'] ) ? $field['first'] : '';
				$values[ $id . '.last' ]  = isset( $field['last'] ) ? $field['last'] : '';
			}
		}
		$form_id = isset( $form_data['id'] ) ? $form_data['id'] : '';
		$title   = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : '';
		$this->capture( $form_id, $title, $values, absint( $entry_id ) );
	}

	/** {@inheritDoc} */
	public function forms() {
		$out   = array();
		$posts = get_posts(
			array(
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
				'numberposts' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- admin-only form list.
			)
		);
		foreach ( $posts as $post ) {
			$data   = function_exists( 'wpforms_decode' ) ? wpforms_decode( $post->post_content ) : json_decode( $post->post_content, true );
			$fields = array();
			if ( is_array( $data ) && ! empty( $data['fields'] ) && is_array( $data['fields'] ) ) {
				foreach ( $data['fields'] as $field ) {
					if ( ! isset( $field['id'], $field['type'] ) ) {
						continue;
					}
					$id            = (string) $field['id'];
					$label         = isset( $field['label'] ) && '' !== $field['label'] ? (string) $field['label'] : $field['type'] . ' #' . $id;
					$fields[ $id ] = array(
						'label' => $label,
						'type'  => (string) $field['type'],
					);
					if ( 'name' === $field['type'] ) {
						$fields[ $id . '.first' ] = array(
							/* translators: %s: field label. */
							'label' => sprintf( __( '%s (first)', 'avoonta' ), $label ),
							'type'  => 'name-part',
						);
						$fields[ $id . '.last' ]  = array(
							/* translators: %s: field label. */
							'label' => sprintf( __( '%s (last)', 'avoonta' ), $label ),
							'type'  => 'name-part',
						);
					}
				}
			}
			$out[ (string) $post->ID ] = array(
				'title'  => (string) $post->post_title,
				'fields' => $fields,
			);
		}
		return $out;
	}
}
