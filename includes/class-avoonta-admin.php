<?php
/**
 * The settings page (Settings > Avoonta, or the agency's own name):
 * connection, form mappings and the activity log.
 * Every action checks manage_options and a nonce.
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens.
 */
final class Avoonta_Admin {

	const SLUG = 'avoonta';
	const CAP  = 'manage_options';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_avoonta_save_connection', array( __CLASS__, 'save_connection' ) );
		add_action( 'admin_post_avoonta_test_connection', array( __CLASS__, 'test_connection' ) );
		add_action( 'admin_post_avoonta_refresh_agents', array( __CLASS__, 'refresh_agents' ) );
		add_action( 'admin_post_avoonta_save_form', array( __CLASS__, 'save_form' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AVOONTA_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * The settings page under Settings, named after the brand.
	 */
	public static function menu() {
		$brand = Avoonta_Settings::brand_name();
		add_options_page(
			$brand,
			$brand,
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'avoonta' ) . '</a>' );
		return $links;
	}

	/**
	 * Styles and script for our page only.
	 *
	 * @param string $hook Page hook.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'avoonta-admin', AVOONTA_URL . 'assets/admin.css', array(), AVOONTA_VERSION );
		wp_enqueue_script( 'avoonta-admin', AVOONTA_URL . 'assets/admin.js', array(), AVOONTA_VERSION, true );
		wp_localize_script(
			'avoonta-admin',
			'avoontaAdmin',
			array(
				'copied' => __( 'Copied', 'avoonta' ),
				'copy'   => __( 'Copy', 'avoonta' ),
			)
		);
	}

	/**
	 * The settings page URL.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	private static function url( $tab = '' ) {
		$args = array( 'page' => self::SLUG );
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'options-general.php' ) );
	}

	/**
	 * Stops unless the user may manage options and the nonce is valid.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'avoonta' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Saves a notice for the next page load.
	 *
	 * @param string $type     success, error or warning.
	 * @param array  $messages Lines.
	 */
	private static function notice( $type, array $messages ) {
		set_transient(
			'avoonta_notice_' . get_current_user_id(),
			array(
				'type'     => $type,
				'messages' => $messages,
			),
			120
		);
	}

	/**
	 * Redirects back to a tab.
	 *
	 * @param string $tab  Tab.
	 * @param string $hash Anchor.
	 */
	private static function back( $tab, $hash = '' ) {
		wp_safe_redirect( self::url( $tab ) . ( '' !== $hash ? '#' . rawurlencode( $hash ) : '' ) );
		exit;
	}

	/**
	 * A posted text value, unslashed and sanitised.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function posted( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run guard() first.
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * Saves the connection tab.
	 */
	public static function save_connection() {
		self::guard( 'avoonta_save_connection' );
		$errors   = array();
		$settings = Avoonta_Settings::all();

		$mode = 'trigger' === self::posted( 'mode' ) ? 'trigger' : 'api';
		$base = Avoonta_Core::sanitize_api_base( self::posted( 'api_base' ) );
		if ( '' === $base ) {
			$errors[] = __( 'The API base URL must be an https address with no path. It was not changed.', 'avoonta' );
			$base     = $settings['api_base'];
		}
		if ( $base !== $settings['api_base'] ) {
			delete_transient( Avoonta_Settings::AGENTS_CACHE );
		}

		$key = trim( self::posted( 'api_key' ) );
		if ( '1' === self::posted( 'remove_api_key' ) ) {
			Avoonta_Settings::set_api_key( '' );
		} elseif ( '' !== $key ) {
			if ( Avoonta_Core::is_valid_api_key( $key ) ) {
				Avoonta_Settings::set_api_key( $key );
			} else {
				$errors[] = __( 'That API key does not look right. Keys start with av_live_ or av_test_. The saved key was not changed.', 'avoonta' );
			}
		}

		$trigger = trim( esc_url_raw( self::posted( 'trigger_url' ), array( 'https' ) ) );
		if ( '1' === self::posted( 'remove_trigger_url' ) ) {
			Avoonta_Settings::set_trigger_url( '' );
		} elseif ( '' !== $trigger ) {
			if ( Avoonta_Core::is_valid_trigger_url( $trigger ) ) {
				Avoonta_Settings::set_trigger_url( $trigger );
			} else {
				$errors[] = __( 'That trigger link does not look right. Copy your AI agent\'s lead link (API & MCP > Trigger links): it starts with https://, ends in /v1/hooks/lead/hk_ and 64 letters and digits, and has no ?test=1.', 'avoonta' );
			}
		}

		Avoonta_Settings::save(
			array(
				'mode'          => $mode,
				'api_base'      => $base,
				'default_agent' => preg_replace( '/[^A-Za-z0-9_\-]/', '', self::posted( 'default_agent' ) ),
				'brand_name'    => Avoonta_Core::truncate( self::posted( 'brand_name' ), 60 ),
			)
		);
		if ( $errors ) {
			self::notice( 'error', $errors );
		} else {
			self::notice( 'success', array( __( 'Settings saved.', 'avoonta' ) ) );
		}
		self::back( 'connection' );
	}

	/**
	 * Tests the API key with GET /v1/me.
	 */
	public static function test_connection() {
		self::guard( 'avoonta_test_connection' );
		if ( 'trigger' === Avoonta_Settings::mode() ) {
			if ( Avoonta_Settings::is_connected() ) {
				self::notice( 'success', array( __( 'The trigger link is saved and looks right. It cannot be tested without sending a lead: submit one of your forms with your own number to try it.', 'avoonta' ) ) );
			} else {
				self::notice( 'error', array( __( 'No valid trigger link is saved yet.', 'avoonta' ) ) );
			}
			self::back( 'connection' );
		}
		if ( '' === Avoonta_Settings::api_key() ) {
			self::notice( 'error', array( __( 'Save an API key first.', 'avoonta' ) ) );
			self::back( 'connection' );
		}
		$res = Avoonta_Api::me();
		if ( 200 === $res['code'] && is_array( $res['body'] ) && isset( $res['body']['workspace']['name'] ) ) {
			$mode = isset( $res['body']['key']['mode'] ) && 'test' === $res['body']['key']['mode'] ? __( 'test key: calls are simulated', 'avoonta' ) : __( 'live key', 'avoonta' );
			self::notice(
				'success',
				array(
					/* translators: 1: workspace name, 2: key mode description. */
					sprintf( __( 'Connected to workspace "%1$s" (%2$s).', 'avoonta' ), sanitize_text_field( (string) $res['body']['workspace']['name'] ), $mode ),
				)
			);
			delete_transient( Avoonta_Settings::AGENTS_CACHE );
		} else {
			self::notice(
				'error',
				array(
					/* translators: %s: error code and message from the API. */
					sprintf( __( 'Connection failed: %s', 'avoonta' ), Avoonta_Api::error_text( $res ) ),
				)
			);
		}
		self::back( 'connection' );
	}

	/**
	 * Reloads the agent list.
	 */
	public static function refresh_agents() {
		self::guard( 'avoonta_refresh_agents' );
		$res = Avoonta_Settings::agents( true );
		if ( '' !== $res['error'] ) {
			/* translators: %s: error code and message from the API. */
			self::notice( 'error', array( sprintf( __( 'Could not load agents: %s', 'avoonta' ), $res['error'] ) ) );
		} else {
			/* translators: %d: number of agents. */
			self::notice( 'success', array( sprintf( _n( '%d agent loaded.', '%d agents loaded.', count( $res['agents'] ), 'avoonta' ), count( $res['agents'] ) ) ) );
		}
		$tab = 'forms' === self::posted( 'tab' ) ? 'forms' : 'connection';
		self::back( $tab );
	}

	/**
	 * Saves one form's mapping. Turning a form on needs a phone field, a
	 * consent checkbox and the consent wording.
	 */
	public static function save_form() {
		self::guard( 'avoonta_save_form' );
		$integration_id = sanitize_key( self::posted( 'integration' ) );
		$form_id        = preg_replace( '/[^A-Za-z0-9_\-]/', '', self::posted( 'form_id' ) );
		$integrations   = avoonta_integrations();
		if ( ! isset( $integrations[ $integration_id ] ) || '' === $form_id || ! $integrations[ $integration_id ]->is_available() ) {
			self::notice( 'error', array( __( 'Unknown form.', 'avoonta' ) ) );
			self::back( 'forms' );
		}
		$integration = $integrations[ $integration_id ];
		$forms       = $integration->forms();
		if ( ! isset( $forms[ $form_id ] ) ) {
			self::notice( 'error', array( __( 'That form no longer exists.', 'avoonta' ) ) );
			self::back( 'forms' );
		}
		$fields = $forms[ $form_id ]['fields'];
		$pick   = static function ( $value ) use ( $fields ) {
			return isset( $fields[ $value ] ) ? (string) $value : '';
		};

		$mapping = array(
			'enabled'      => '1' === self::posted( 'enabled' ),
			'agent_id'     => preg_replace( '/[^A-Za-z0-9_\-]/', '', self::posted( 'agent_id' ) ),
			'phone'        => $pick( self::posted( 'phone' ) ),
			'first_name'   => $pick( self::posted( 'first_name' ) ),
			'last_name'    => $pick( self::posted( 'last_name' ) ),
			'email'        => $pick( self::posted( 'email' ) ),
			'notes'        => $pick( self::posted( 'notes' ) ),
			'consent'      => '',
			'consent_text' => '',
		);
		$consent = $pick( self::posted( 'consent' ) );
		if ( '' !== $consent && $integration->is_consent_type( $fields[ $consent ]['type'] ) ) {
			$mapping['consent'] = $consent;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the nonce.
		$mapping['consent_text'] = isset( $_POST['consent_text'] ) ? Avoonta_Core::truncate( sanitize_textarea_field( wp_unslash( $_POST['consent_text'] ) ), 1000 ) : '';

		$errors = array();
		if ( $mapping['enabled'] ) {
			if ( '' === $mapping['phone'] ) {
				$errors[] = __( 'Choose the phone field.', 'avoonta' );
			}
			if ( '' === $mapping['consent'] ) {
				$errors[] = __( 'Choose the consent checkbox. Leads are only sent when it is ticked.', 'avoonta' );
			}
			if ( strlen( trim( $mapping['consent_text'] ) ) < 20 ) {
				$errors[] = __( 'Paste the exact consent wording shown next to the checkbox.', 'avoonta' );
			}
			$settings = Avoonta_Settings::all();
			if ( 'api' === Avoonta_Settings::mode() && '' === $mapping['agent_id'] && '' === $settings['default_agent'] ) {
				$errors[] = __( 'Choose an agent for this form, or a default agent on the Connection tab.', 'avoonta' );
			}
			if ( $errors ) {
				$mapping['enabled'] = false;
				array_unshift( $errors, __( 'The mapping was saved but the form was left off:', 'avoonta' ) );
			}
		}
		Avoonta_Settings::save_form( $integration_id . ':' . $form_id, $mapping );
		if ( $errors ) {
			self::notice( 'error', $errors );
		} else {
			self::notice( 'success', array( $mapping['enabled'] ? __( 'Saved. New entries of this form will be called.', 'avoonta' ) : __( 'Saved. This form is off.', 'avoonta' ) ) );
		}
		self::back( 'forms', 'avoonta-' . $integration_id . '-' . $form_id );
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch only.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		$tabs = array(
			'connection' => __( 'Connection', 'avoonta' ),
			'forms'      => __( 'Forms', 'avoonta' ),
			'log'        => __( 'Activity log', 'avoonta' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'connection';
		}
		echo '<div class="wrap avoonta-wrap"><h1>' . esc_html( Avoonta_Settings::brand_name() ) . '</h1>';
		echo '<p class="avoonta-lede">' . esc_html__( 'Your AI agent calls new form leads within seconds, but only leads who ticked your consent box.', 'avoonta' ) . '</p>';
		self::render_notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( $key ) ),
				$key === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		if ( 'forms' === $tab ) {
			self::render_forms();
		} elseif ( 'log' === $tab ) {
			self::render_log();
		} else {
			self::render_connection();
		}
		echo '</div>';
	}

	/**
	 * Shows and clears the saved notice.
	 */
	private static function render_notice() {
		$key    = 'avoonta_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice['type'], array( 'success', 'error', 'warning' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible">';
		foreach ( (array) $notice['messages'] as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Agent <option>s.
	 *
	 * @param array  $agents     Agents.
	 * @param string $selected   Selected id.
	 * @param string $none_label Label of the empty choice.
	 */
	private static function agent_options( array $agents, $selected, $none_label ) {
		echo '<option value="">' . esc_html( $none_label ) . '</option>';
		$found = false;
		foreach ( $agents as $agent ) {
			$label = $agent['name'] . ( '' !== $agent['label'] ? ' (' . $agent['label'] . ')' : '' );
			if ( ! $agent['active'] ) {
				$label .= ' - ' . __( 'switched off or paused', 'avoonta' );
			}
			$found = $found || $agent['id'] === $selected;
			printf( '<option value="%s"%s>%s</option>', esc_attr( $agent['id'] ), selected( $agent['id'], $selected, false ), esc_html( $label ) );
		}
		if ( '' !== $selected && ! $found ) {
			printf( '<option value="%s" selected>%s</option>', esc_attr( $selected ), esc_html( $selected ) );
		}
	}

	/**
	 * The connection tab.
	 */
	private static function render_connection() {
		$settings = Avoonta_Settings::all();
		$mode     = Avoonta_Settings::mode();
		$key      = Avoonta_Settings::api_key();
		$trigger  = Avoonta_Settings::trigger_url();
		$agents   = Avoonta_Settings::agents();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="avoonta-card">
			<input type="hidden" name="action" value="avoonta_save_connection">
			<?php wp_nonce_field( 'avoonta_save_connection' ); ?>
			<h2><?php esc_html_e( 'How to connect', 'avoonta' ); ?></h2>
			<fieldset>
				<label class="avoonta-radio"><input type="radio" name="mode" value="api" <?php checked( 'api', $mode ); ?>> <strong><?php esc_html_e( 'API key (recommended)', 'avoonta' ); ?></strong> &mdash; <?php esc_html_e( 'choose the agent per form; the consent wording and page are saved with every call.', 'avoonta' ); ?></label>
				<label class="avoonta-radio"><input type="radio" name="mode" value="trigger" <?php checked( 'trigger', $mode ); ?>> <strong><?php esc_html_e( 'Trigger link', 'avoonta' ); ?></strong> &mdash; <?php esc_html_e( 'one agent for every form, no API key.', 'avoonta' ); ?></label>
			</fieldset>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="avoonta-api-key"><?php esc_html_e( 'API key', 'avoonta' ); ?></label></th>
					<td>
						<?php if ( '' !== $key ) : ?>
							<p>
								<code><?php echo esc_html( Avoonta_Core::mask_key( $key ) ); ?></code>
								<?php $key_mode = Avoonta_Core::key_mode( $key ); ?>
								<?php if ( 'test' === $key_mode ) : ?>
									<span class="avoonta-badge avoonta-badge-test"><?php esc_html_e( 'Test key: calls are simulated, nobody is dialed', 'avoonta' ); ?></span>
								<?php elseif ( 'live' === $key_mode ) : ?>
									<span class="avoonta-badge avoonta-badge-live"><?php esc_html_e( 'Live key: real calls', 'avoonta' ); ?></span>
								<?php endif; ?>
							</p>
							<label><input type="checkbox" name="remove_api_key" value="1"> <?php esc_html_e( 'Remove the saved key', 'avoonta' ); ?></label>
						<?php endif; ?>
						<input type="password" id="avoonta-api-key" name="api_key" class="regular-text" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $key ? __( 'Leave empty to keep the saved key', 'avoonta' ) : 'av_live_...' ); ?>">
						<p class="description"><?php esc_html_e( 'In the app: API & MCP > API keys. A key starting with av_test_ places simulated calls only. The key is stored in this site\'s database and never shown again in full.', 'avoonta' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="avoonta-default-agent"><?php esc_html_e( 'Default agent', 'avoonta' ); ?></label></th>
					<td>
						<select id="avoonta-default-agent" name="default_agent">
							<?php self::agent_options( $agents['agents'], $settings['default_agent'], __( 'Choose an agent', 'avoonta' ) ); ?>
						</select>
						<?php if ( '' !== $agents['error'] ) : ?>
							<p class="avoonta-error"><?php echo esc_html( sprintf( /* translators: %s: error from the API. */ __( 'Could not load agents: %s', 'avoonta' ), $agents['error'] ) ); ?></p>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Used by every form that does not pick its own agent. Only published agents are listed. API key only.', 'avoonta' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="avoonta-trigger-url"><?php esc_html_e( 'Trigger link', 'avoonta' ); ?></label></th>
					<td>
						<?php if ( '' !== $trigger ) : ?>
							<p><code><?php echo esc_html( Avoonta_Core::mask_trigger_url( $trigger ) ); ?></code></p>
							<label><input type="checkbox" name="remove_trigger_url" value="1"> <?php esc_html_e( 'Remove the saved link', 'avoonta' ); ?></label>
						<?php endif; ?>
						<input type="password" id="avoonta-trigger-url" name="trigger_url" class="large-text" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $trigger ? __( 'Leave empty to keep the saved link', 'avoonta' ) : 'https://.../v1/hooks/lead/hk_...' ); ?>">
						<p class="description"><?php esc_html_e( 'In the app: API & MCP > Trigger links, or your AI agent\'s lead link. Switch the link on first. Agencies with their own domain can paste the link on that domain. The link is a password: it is kept on this server and never put in your pages.', 'avoonta' ); ?></p>
					</td>
				</tr>
			</table>

			<details class="avoonta-advanced">
				<summary><?php esc_html_e( 'Advanced', 'avoonta' ); ?></summary>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="avoonta-brand-name"><?php esc_html_e( 'Name shown in WordPress', 'avoonta' ); ?></label></th>
						<td>
							<input type="text" id="avoonta-brand-name" name="brand_name" class="regular-text" maxlength="60" value="<?php echo esc_attr( $settings['brand_name'] ); ?>" placeholder="<?php echo esc_attr__( 'Avoonta', 'avoonta' ); ?>">
							<p class="description"><?php esc_html_e( 'For agencies: the name of this settings page and its menu item, so your clients see your brand.', 'avoonta' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="avoonta-api-base"><?php esc_html_e( 'API base URL', 'avoonta' ); ?></label></th>
						<td>
							<input type="url" id="avoonta-api-base" name="api_base" class="regular-text" value="<?php echo esc_attr( $settings['api_base'] ); ?>">
							<p class="description"><?php esc_html_e( 'Leave as it is unless your provider gave you another API address. With an API key the plugin only sends data to this address; with a trigger link, only to the link\'s own address.', 'avoonta' ); ?></p>
						</td>
					</tr>
				</table>
			</details>
			<?php submit_button( __( 'Save settings', 'avoonta' ) ); ?>
		</form>

		<div class="avoonta-actions">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avoonta_test_connection">
				<?php wp_nonce_field( 'avoonta_test_connection' ); ?>
				<?php submit_button( __( 'Test connection', 'avoonta' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php self::refresh_button( 'connection' ); ?>
		</div>
		<?php
	}

	/**
	 * "Refresh agents" button.
	 *
	 * @param string $tab Tab to return to.
	 */
	private static function refresh_button( $tab ) {
		if ( 'api' !== Avoonta_Settings::mode() || '' === Avoonta_Settings::api_key() ) {
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="avoonta_refresh_agents">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php wp_nonce_field( 'avoonta_refresh_agents' ); ?>
			<?php submit_button( __( 'Refresh agents', 'avoonta' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * The consent sentence site owners can paste next to their checkbox.
	 *
	 * @return string
	 */
	public static function recommended_consent() {
		$name = wp_strip_all_tags( get_bloginfo( 'name' ) );
		if ( '' === trim( $name ) ) {
			$name = __( 'our company', 'avoonta' );
		}
		/* translators: %s: site or business name. */
		return sprintf( __( 'I agree that %s may call and text me at the number I entered, including with an AI assistant and automated technology, about my request. Consent is not a condition of purchase. Message and data rates may apply. Reply STOP to opt out.', 'avoonta' ), $name );
	}

	/**
	 * Field <option>s.
	 *
	 * @param array  $fields     Fields.
	 * @param string $selected   Selected key.
	 * @param string $none_label Label of the empty choice, or "" for none.
	 */
	private static function field_options( array $fields, $selected, $none_label ) {
		if ( '' !== $none_label ) {
			echo '<option value="">' . esc_html( $none_label ) . '</option>';
		}
		foreach ( $fields as $key => $field ) {
			printf(
				'<option value="%s" data-label="%s"%s>%s</option>',
				esc_attr( (string) $key ),
				esc_attr( $field['label'] ),
				selected( (string) $key, $selected, false ),
				esc_html( $field['label'] . ' [' . $key . ']' )
			);
		}
	}

	/**
	 * The forms tab.
	 */
	private static function render_forms() {
		$available = array_filter(
			avoonta_integrations(),
			static function ( $i ) {
				return $i->is_available();
			}
		);
		$mode      = Avoonta_Settings::mode();
		$agents    = Avoonta_Settings::agents();
		$consent   = self::recommended_consent();
		?>
		<div class="avoonta-card avoonta-consent-help">
			<h2><?php esc_html_e( 'Consent comes first', 'avoonta' ); ?></h2>
			<p><?php esc_html_e( 'Add a checkbox to each form whose label is the consent wording, and do not tick it by default. A lead is sent only when the box is ticked. The page address, the time and the wording are saved with the call.', 'avoonta' ); ?></p>
			<p><strong><?php esc_html_e( 'Ready-to-paste consent wording:', 'avoonta' ); ?></strong></p>
			<div class="avoonta-copy-row">
				<textarea readonly rows="3" class="large-text" id="avoonta-recommended-consent"><?php echo esc_textarea( $consent ); ?></textarea>
				<button type="button" class="button avoonta-copy" data-target="avoonta-recommended-consent"><?php esc_html_e( 'Copy', 'avoonta' ); ?></button>
			</div>
			<?php if ( ! Avoonta_Settings::is_connected() ) : ?>
				<p class="avoonta-error"><?php esc_html_e( 'Not connected yet: add an API key or a trigger link on the Connection tab, or nothing will be sent.', 'avoonta' ); ?></p>
			<?php endif; ?>
			<?php self::refresh_button( 'forms' ); ?>
		</div>
		<?php
		if ( ! $available ) {
			echo '<p>' . esc_html__( 'No supported form plugin is active. Supported: Contact Form 7, WPForms, Gravity Forms, Elementor Pro Forms, Ninja Forms, Fluent Forms and Formidable Forms.', 'avoonta' ) . '</p>';
			return;
		}
		foreach ( $available as $integration ) {
			echo '<h2 class="avoonta-integration-title">' . esc_html( $integration->label() ) . '</h2>';
			try {
				$forms = $integration->forms();
			} catch ( \Throwable $e ) {
				$forms = array();
			}
			if ( ! $forms ) {
				echo '<p>' . esc_html__( 'No forms found.', 'avoonta' ) . '</p>';
				continue;
			}
			foreach ( $forms as $form_id => $form ) {
				self::render_form_mapping( $integration, (string) $form_id, $form, $mode, $agents['agents'] );
			}
		}
	}

	/**
	 * Why a form cannot send calls because of consent, or "" when its
	 * consent checkbox and wording are mapped. A form with a problem never
	 * sends a lead.
	 *
	 * @param array $map            Saved mapping.
	 * @param array $consent_fields The form's checkbox-type fields.
	 * @return string
	 */
	private static function consent_problem( array $map, array $consent_fields ) {
		if ( ! $consent_fields ) {
			return __( 'No calls can be sent from this form: it has no consent checkbox. Add an unticked checkbox with your consent wording to the form, then map it here.', 'avoonta' );
		}
		if ( '' === $map['consent'] || ! isset( $consent_fields[ $map['consent'] ] ) ) {
			return __( 'No calls can be sent from this form until you map its consent checkbox below.', 'avoonta' );
		}
		if ( strlen( trim( (string) $map['consent_text'] ) ) < 20 ) {
			return __( 'No calls can be sent from this form until you paste the exact consent wording below.', 'avoonta' );
		}
		return '';
	}

	/**
	 * One form's mapping.
	 *
	 * @param Avoonta_Integration $integration Integration.
	 * @param string              $form_id     Form id.
	 * @param array               $form        Form title and fields.
	 * @param string              $mode        api or trigger.
	 * @param array               $agents      Agents.
	 */
	private static function render_form_mapping( $integration, $form_id, array $form, $mode, array $agents ) {
		$map            = Avoonta_Settings::form( $integration->id() . ':' . $form_id );
		$anchor         = 'avoonta-' . $integration->id() . '-' . $form_id;
		$consent_fields = array();
		foreach ( $form['fields'] as $key => $field ) {
			if ( $integration->is_consent_type( $field['type'] ) ) {
				$consent_fields[ $key ] = $field;
			}
		}
		$title   = '' !== $form['title'] ? $form['title'] : __( '(no title)', 'avoonta' );
		$problem = self::consent_problem( $map, $consent_fields );
		?>
		<details class="avoonta-form" id="<?php echo esc_attr( $anchor ); ?>"<?php echo ( $map['enabled'] && '' !== $problem ) ? ' open' : ''; ?>>
			<summary>
				<span class="avoonta-form-title"><?php echo esc_html( $title ); ?></span>
				<span class="avoonta-muted">#<?php echo esc_html( $form_id ); ?></span>
				<?php if ( $map['enabled'] && '' !== $problem ) : ?>
					<span class="avoonta-badge avoonta-badge-error"><?php esc_html_e( 'Blocked: no consent checkbox', 'avoonta' ); ?></span>
				<?php elseif ( $map['enabled'] ) : ?>
					<span class="avoonta-badge avoonta-badge-live"><?php esc_html_e( 'On', 'avoonta' ); ?></span>
				<?php else : ?>
					<span class="avoonta-badge"><?php esc_html_e( 'Off', 'avoonta' ); ?></span>
					<?php if ( ! $consent_fields ) : ?>
						<span class="avoonta-badge avoonta-badge-error"><?php esc_html_e( 'No consent checkbox: cannot send calls', 'avoonta' ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
			</summary>
			<?php if ( '' !== $problem ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $problem ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="avoonta_save_form">
				<input type="hidden" name="integration" value="<?php echo esc_attr( $integration->id() ); ?>">
				<input type="hidden" name="form_id" value="<?php echo esc_attr( $form_id ); ?>">
				<?php wp_nonce_field( 'avoonta_save_form' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Send leads', 'avoonta' ); ?></th>
						<td><label><input type="checkbox" name="enabled" value="1" <?php checked( $map['enabled'] ); ?>> <?php esc_html_e( 'Call new entries of this form', 'avoonta' ); ?></label></td>
					</tr>
					<?php if ( 'api' === $mode ) : ?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $anchor ); ?>-agent"><?php esc_html_e( 'Agent', 'avoonta' ); ?></label></th>
						<td><select id="<?php echo esc_attr( $anchor ); ?>-agent" name="agent_id"><?php self::agent_options( $agents, $map['agent_id'], __( 'Default agent', 'avoonta' ) ); ?></select></td>
					</tr>
					<?php else : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Agent', 'avoonta' ); ?></th>
						<td><p class="description"><?php esc_html_e( 'The trigger link decides the agent.', 'avoonta' ); ?></p></td>
					</tr>
					<?php endif; ?>
					<?php
					$rows = array(
						'phone'      => array( __( 'Phone (required)', 'avoonta' ), __( 'Choose a field', 'avoonta' ) ),
						'first_name' => array( __( 'First name', 'avoonta' ), __( 'Not sent', 'avoonta' ) ),
						'last_name'  => array( __( 'Last name', 'avoonta' ), __( 'Not sent', 'avoonta' ) ),
						'email'      => array( __( 'Email', 'avoonta' ), __( 'Not sent', 'avoonta' ) ),
						'notes'      => array( __( 'Notes for the agent', 'avoonta' ), __( 'Not sent', 'avoonta' ) ),
					);
					foreach ( $rows as $key => $labels ) :
						?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $anchor . '-' . $key ); ?>"><?php echo esc_html( $labels[0] ); ?></label></th>
						<td><select id="<?php echo esc_attr( $anchor . '-' . $key ); ?>" name="<?php echo esc_attr( $key ); ?>"><?php self::field_options( $form['fields'], $map[ $key ], $labels[1] ); ?></select></td>
					</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $anchor ); ?>-consent"><?php esc_html_e( 'Consent checkbox (required)', 'avoonta' ); ?></label></th>
						<td>
							<?php if ( $consent_fields ) : ?>
								<select id="<?php echo esc_attr( $anchor ); ?>-consent" name="consent" class="avoonta-consent-field" data-text="<?php echo esc_attr( $anchor ); ?>-consent-text"><?php self::field_options( $consent_fields, $map['consent'], __( 'Choose the checkbox', 'avoonta' ) ); ?></select>
								<p class="description"><?php esc_html_e( 'If this box is not ticked, the lead is not sent.', 'avoonta' ); ?></p>
							<?php else : ?>
								<p class="avoonta-error"><?php esc_html_e( 'This form has no checkbox yet. Add a checkbox (or acceptance/consent field) with the consent wording, then come back.', 'avoonta' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $anchor ); ?>-consent-text"><?php esc_html_e( 'Consent wording (required)', 'avoonta' ); ?></label></th>
						<td>
							<textarea id="<?php echo esc_attr( $anchor ); ?>-consent-text" name="consent_text" rows="3" class="large-text" maxlength="1000"><?php echo esc_textarea( $map['consent_text'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The exact words next to the checkbox. They are saved with every call as proof of consent.', 'avoonta' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save form', 'avoonta' ), 'primary', 'submit', false ); ?>
			</form>
		</details>
		<?php
	}

	/**
	 * Status label.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'queued'   => __( 'Queued', 'avoonta' ),
			'sending'  => __( 'Sending', 'avoonta' ),
			'retrying' => __( 'Will retry', 'avoonta' ),
			'sent'     => __( 'Sent', 'avoonta' ),
			'failed'   => __( 'Failed', 'avoonta' ),
			'skipped'  => __( 'Not sent', 'avoonta' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * The activity log tab.
	 */
	private static function render_log() {
		$rows = Avoonta_Log::recent();
		echo '<p>' . esc_html__( 'The last 200 form entries this plugin handled. Phone numbers are masked. Call results are in your dashboard under Leads & Calls.', 'avoonta' ) . '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing yet.', 'avoonta' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped avoonta-log">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time (UTC)', 'avoonta' ); ?></th>
					<th><?php esc_html_e( 'Form', 'avoonta' ); ?></th>
					<th><?php esc_html_e( 'Phone', 'avoonta' ); ?></th>
					<th><?php esc_html_e( 'Status', 'avoonta' ); ?></th>
					<th><?php esc_html_e( 'Tries', 'avoonta' ); ?></th>
					<th><?php esc_html_e( 'Order ID', 'avoonta' ); ?></th>
					<th><?php esc_html_e( 'Error', 'avoonta' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row['updated_at'] ); ?></td>
					<td><?php echo esc_html( $row['form_title'] . ' (' . $row['source'] . ' #' . $row['form_id'] . ')' ); ?></td>
					<td><code><?php echo esc_html( $row['phone_masked'] ); ?></code></td>
					<td>
						<span class="avoonta-status avoonta-status-<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( self::status_label( $row['status'] ) ); ?></span>
						<?php if ( (int) $row['is_test'] ) : ?>
							<span class="avoonta-badge avoonta-badge-test"><?php esc_html_e( 'test', 'avoonta' ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) (int) $row['attempts'] ); ?></td>
					<td><code><?php echo esc_html( $row['order_id'] ); ?></code></td>
					<td><?php echo esc_html( $row['error'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
