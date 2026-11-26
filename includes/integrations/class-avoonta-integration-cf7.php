<?php
/**
 * Contact Form 7.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contact Form 7 integration. Hooks wpcf7_submit and sends only submissions
 * that passed validation and the spam check (mail sent, or mail failed).
 */
class Avoonta_Integration_CF7 extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'acceptance', 'checkbox' );

	/** {@inheritDoc} */
	public function id() {
		return 'cf7';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Contact Form 7';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return class_exists( 'WPCF7_ContactForm' ) && class_exists( 'WPCF7_Submission' );
	}

	/** {@inheritDoc} */
	public function register() {
		add_action( 'wpcf7_submit', array( $this, 'on_submit' ), 10, 2 );
	}

	/**
	 * Submission hook.
	 *
	 * @param WPCF7_ContactForm $form   Form.
	 * @param array             $result Result with "status".
	 */
	public function on_submit( $form, $result ) {
		$status = is_array( $result ) && isset( $result['status'] ) ? $result['status'] : '';
		if ( ! in_array( $status, array( 'mail_sent', 'mail_failed' ), true ) || ! is_object( $form ) ) {
			return;
		}
		$submission = WPCF7_Submission::get_instance();
		if ( ! $submission ) {
			return;
		}
		$values = (array) $submission->get_posted_data();
		$url    = (string) $submission->get_meta( 'url' );
		$this->capture( $form->id(), $form->title(), $values, '', $url );
	}

	/** {@inheritDoc} */
	public function forms() {
		$out = array();
		foreach ( WPCF7_ContactForm::find( array( 'posts_per_page' => 200 ) ) as $form ) { // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- admin-only form list.
			$fields = array();
			foreach ( $form->scan_form_tags() as $tag ) {
				if ( empty( $tag->name ) ) {
					continue;
				}
				$fields[ (string) $tag->name ] = array(
					'label' => (string) $tag->name,
					'type'  => (string) $tag->basetype,
				);
			}
			$out[ (string) $form->id() ] = array(
				'title'  => (string) $form->title(),
				'fields' => $fields,
			);
		}
		return $out;
	}
}
