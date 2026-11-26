<?php
/**
 * Elementor Pro Forms.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor Pro Forms integration (elementor_pro/forms/new_record). An
 * Elementor form lives inside a page, so its id here is "<page id>-<form
 * element id>". Field keys are the fields' "ID" (custom_id) in Elementor.
 */
class Avoonta_Integration_Elementor extends Avoonta_Integration {

	/**
	 * Consent field types.
	 *
	 * @var string[]
	 */
	protected $consent_types = array( 'acceptance', 'checkbox' );

	/** {@inheritDoc} */
	public function id() {
		return 'elementor';
	}

	/** {@inheritDoc} */
	public function label() {
		return 'Elementor Pro Forms';
	}

	/** {@inheritDoc} */
	public function is_available() {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}

	/** {@inheritDoc} */
	public function register() {
		add_action( 'elementor_pro/forms/new_record', array( $this, 'on_submit' ), 10, 2 );
	}

	/**
	 * Submission hook.
	 *
	 * @param object $record  ElementorPro\Modules\Forms\Classes\Form_Record.
	 * @param object $handler Ajax handler.
	 */
	public function on_submit( $record, $handler ) {
		unset( $handler );
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$values = array();
		foreach ( (array) $record->get( 'fields' ) as $key => $field ) {
			$values[ (string) $key ] = isset( $field['raw_value'] ) ? $field['raw_value'] : ( isset( $field['value'] ) ? $field['value'] : '' );
		}
		$element_id = (string) $record->get_form_settings( 'id' );
		$post_id    = absint( $record->get_form_settings( 'form_post_id' ) );
		if ( ! $post_id && isset( $_POST['post_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Elementor verified this request before the hook.
			$post_id = absint( wp_unslash( $_POST['post_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		$meta     = (array) $record->get( 'meta' );
		$page_url = isset( $meta['page_url']['value'] ) ? (string) $meta['page_url']['value'] : '';
		$this->capture( $post_id . '-' . $element_id, (string) $record->get_form_settings( 'form_name' ), $values, '', $page_url );
	}

	/** {@inheritDoc} */
	public function forms() {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '"widgetType":"form"' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin-only scan of Elementor page data for forms.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value, p.post_title FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_elementor_data' AND pm.meta_value LIKE %s AND p.post_type <> 'revision' AND p.post_status IN ('publish', 'private', 'future', 'draft') ORDER BY p.ID DESC LIMIT 200",
				$like
			)
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$data = json_decode( (string) $row->meta_value, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			foreach ( self::find_forms( $data ) as $element ) {
				$settings = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
				$fields   = array();
				foreach ( isset( $settings['form_fields'] ) ? (array) $settings['form_fields'] : array() as $field ) {
					if ( empty( $field['custom_id'] ) ) {
						continue;
					}
					$type = isset( $field['field_type'] ) ? (string) $field['field_type'] : 'text';
					if ( in_array( $type, array( 'html', 'step', 'recaptcha', 'recaptcha_v3', 'honeypot' ), true ) ) {
						continue;
					}
					$label                                  = isset( $field['field_label'] ) && '' !== $field['field_label'] ? (string) $field['field_label'] : (string) $field['custom_id'];
					$fields[ (string) $field['custom_id'] ] = array(
						'label' => $label,
						'type'  => $type,
					);
				}
				$name                                        = isset( $settings['form_name'] ) && '' !== $settings['form_name'] ? (string) $settings['form_name'] : __( 'Form', 'avoonta' );
				$out[ $row->post_id . '-' . $element['id'] ] = array(
					/* translators: 1: form name, 2: page title. */
					'title'  => sprintf( __( '%1$s on "%2$s"', 'avoonta' ), $name, (string) $row->post_title ),
					'fields' => $fields,
				);
			}
		}
		return $out;
	}

	/**
	 * Every form widget in an Elementor element tree.
	 *
	 * @param array $elements Elements.
	 * @return array
	 */
	private static function find_forms( array $elements ) {
		$found = array();
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['widgetType'], $element['id'] ) && 'form' === $element['widgetType'] ) {
				$found[] = $element;
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$found = array_merge( $found, self::find_forms( $element['elements'] ) );
			}
		}
		return $found;
	}
}
