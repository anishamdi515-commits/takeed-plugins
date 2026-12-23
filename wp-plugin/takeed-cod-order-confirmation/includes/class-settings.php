<?php
/**
 * Settings page: WooCommerce → Takeed.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the store owner's own Meta credentials and the flow options in one option.
 */
final class Settings {

	const OPTION     = 'codcw_settings';
	const PAGE       = 'codcw-settings';
	const CAPABILITY = 'manage_woocommerce';
	const SECRETS    = array( 'access_token', 'app_secret' );

	const DEFAULTS = array(
		'access_token'      => '',
		'phone_number_id'   => '',
		'app_secret'        => '',
		'verify_token'      => '',
		'template_confirm'  => '',
		'template_reminder' => '',
		'reminder_hours'    => 6,
		'language'          => 'ar',
		'slip_language'     => 'ar',
		// Quick Confirm (wa.me button, no API).
		'qc_template'       => 'ar',
		'qc_templates'      => array(),
		'qc_expiry_hours'   => 72,
		'qc_followup_hours' => 24,
		'qc_reminders'      => array(),
		'store_whatsapp'    => '',
		'thankyou_button'   => 0,
		// Savings estimate.
		'shipping_cost'     => '',
		'shipping_currency' => '',
	);

	const MODE_AUTO  = 'auto';
	const MODE_QUICK = 'quick';

	/**
	 * Hook the settings page.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
	}

	/**
	 * All settings merged over the defaults.
	 *
	 * @return array
	 */
	public function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( $key ) {
		$all = $this->all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Reminder delay in seconds.
	 *
	 * @return int
	 */
	public function reminder_delay() {
		return max( 1, (int) $this->get( 'reminder_hours' ) ) * HOUR_IN_SECONDS;
	}

	/**
	 * Whether everything needed to send a message is filled in.
	 *
	 * @return bool
	 */
	public function can_send() {
		return '' !== $this->get( 'access_token' ) && '' !== $this->get( 'phone_number_id' ) && '' !== $this->get( 'template_confirm' );
	}

	/**
	 * Auto mode when the WhatsApp Cloud API is configured, Quick mode (wa.me buttons) otherwise.
	 *
	 * @return string
	 */
	public function mode() {
		return $this->can_send() ? self::MODE_AUTO : self::MODE_QUICK;
	}

	/**
	 * Hours a Quick Confirm link stays valid (1 to 720).
	 *
	 * @return int
	 */
	public function qc_expiry() {
		return min( 720, max( 1, (int) $this->get( 'qc_expiry_hours' ) ) ) * HOUR_IN_SECONDS;
	}

	/**
	 * Seconds after the Quick message before an unanswered order shows in the follow-up list (1 to 72 hours), and again
	 * after the follow-up message before it can be marked "no reply".
	 *
	 * @return int
	 */
	public function qc_followup_delay() {
		return min( 72, max( 1, (int) $this->get( 'qc_followup_hours' ) ) ) * HOUR_IN_SECONDS;
	}

	/**
	 * Average round-trip shipping cost of one refused parcel (0 when not set).
	 *
	 * @return float
	 */
	public function shipping_cost() {
		return Savings::parse_cost( $this->get( 'shipping_cost' ) );
	}

	/**
	 * Currency code of that cost (the store currency unless the owner chose another).
	 *
	 * @return string
	 */
	public function shipping_currency() {
		$code = strtoupper( (string) $this->get( 'shipping_currency' ) );
		if ( 1 === preg_match( '/^[A-Z]{3}$/', $code ) ) {
			return $code;
		}
		$store = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : '';
		return 1 === preg_match( '/^[A-Z]{3}$/', $store ) ? $store : 'USD';
	}

	/**
	 * Add the submenu under WooCommerce.
	 */
	public function add_page() {
		add_submenu_page(
			'woocommerce',
			__( 'Takeed', 'takeed-cod-order-confirmation' ),
			__( 'Takeed', 'takeed-cod-order-confirmation' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option with its sanitizer (the Settings API adds the nonce and checks it).
	 */
	public function register_setting() {
		register_setting(
			'codcw',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::DEFAULTS,
			)
		);
	}

	/**
	 * Clean submitted values. Empty secret fields keep the saved secret (they are never echoed back).
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? wp_unslash( $input ) : array();
		$old   = $this->all();
		$out   = array();
		foreach ( array( 'access_token', 'app_secret', 'verify_token' ) as $key ) {
			$value       = isset( $input[ $key ] ) ? trim( sanitize_text_field( $input[ $key ] ) ) : '';
			$out[ $key ] = ( '' === $value && in_array( $key, self::SECRETS, true ) ) ? $old[ $key ] : $value;
		}
		$out['phone_number_id'] = isset( $input['phone_number_id'] ) ? preg_replace( '/\D+/', '', (string) $input['phone_number_id'] ) : '';
		foreach ( array( 'template_confirm', 'template_reminder' ) as $key ) {
			// Meta template names: lower-case letters, digits and underscores.
			$out[ $key ] = isset( $input[ $key ] ) ? preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $input[ $key ] ) ) : '';
		}
		$hours                 = isset( $input['reminder_hours'] ) ? absint( $input['reminder_hours'] ) : self::DEFAULTS['reminder_hours'];
		$out['reminder_hours'] = min( 72, max( 1, $hours ) );
		$lang                  = isset( $input['language'] ) ? sanitize_key( $input['language'] ) : '';
		$out['language']       = in_array( $lang, array( 'ar', 'fr', 'en' ), true ) ? $lang : 'ar';
		$slip                  = isset( $input['slip_language'] ) && is_string( $input['slip_language'] ) ? sanitize_key( $input['slip_language'] ) : '';
		$out['slip_language']  = in_array( $slip, array( 'ar', 'fr', 'en' ), true ) ? $slip : 'ar';
		return $out + $this->sanitize_quick( $input, $old );
	}

	/**
	 * Clean the Quick Confirm and savings fields. A field missing from the submitted form keeps its saved value, so the
	 * other forms (wizard, API settings) never wipe it.
	 *
	 * @param array $input Submitted values (already unslashed).
	 * @param array $old   Saved settings.
	 * @return array
	 */
	public function sanitize_quick( array $input, array $old ) {
		$out                 = array();
		$out['qc_template']  = isset( $input['qc_template'] ) ? Quick_Templates::normalize_key( $input['qc_template'] ) : Quick_Templates::normalize_key( $old['qc_template'] );
		$templates           = isset( $input['qc_templates'] ) && is_array( $input['qc_templates'] ) ? $input['qc_templates'] : ( is_array( $old['qc_templates'] ) ? $old['qc_templates'] : array() );
		$out['qc_templates'] = array();
		$defaults            = Quick_Templates::defaults();
		foreach ( $templates as $key => $text ) {
			if ( ! is_string( $key ) || ! isset( $defaults[ $key ] ) || ! is_string( $text ) ) {
				continue;
			}
			$text = substr( sanitize_textarea_field( $text ), 0, Quick_Templates::MAX_LENGTH );
			// Only keep what differs from the default (the default text can then improve in an update).
			if ( '' !== trim( $text ) && str_replace( "\r", '', $text ) !== $defaults[ $key ]['text'] ) {
				$out['qc_templates'][ $key ] = $text;
			}
		}
		$out['qc_reminders']      = self::clean_texts(
			isset( $input['qc_reminders'] ) && is_array( $input['qc_reminders'] ) ? $input['qc_reminders'] : ( is_array( $old['qc_reminders'] ) ? $old['qc_reminders'] : array() ),
			Quick_Templates::reminders()
		);
		$followup                 = isset( $input['qc_followup_hours'] ) ? absint( $input['qc_followup_hours'] ) : (int) $old['qc_followup_hours'];
		$out['qc_followup_hours'] = min( 72, max( 1, $followup ? $followup : 24 ) );
		$hours                    = isset( $input['qc_expiry_hours'] ) ? absint( $input['qc_expiry_hours'] ) : (int) $old['qc_expiry_hours'];
		$out['qc_expiry_hours']   = min( 720, max( 1, $hours ? $hours : 72 ) );
		$out['store_whatsapp']    = isset( $input['store_whatsapp'] ) && is_string( $input['store_whatsapp'] ) ? substr( preg_replace( '/\D+/', '', $input['store_whatsapp'] ), 0, 15 ) : (string) $old['store_whatsapp'];
		$out['thankyou_button']   = isset( $input['_quick_form'] ) ? ( empty( $input['thankyou_button'] ) ? 0 : 1 ) : (int) $old['thankyou_button'];
		if ( isset( $input['shipping_cost'] ) ) {
			$cost                 = Savings::parse_cost( $input['shipping_cost'] );
			$out['shipping_cost'] = $cost > 0 ? (string) $cost : '';
		} else {
			$out['shipping_cost'] = (string) $old['shipping_cost'];
		}
		if ( isset( $input['shipping_currency'] ) ) {
			$code                     = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $input['shipping_currency'] ) );
			$out['shipping_currency'] = 3 === strlen( $code ) ? $code : '';
		} else {
			$out['shipping_currency'] = (string) $old['shipping_currency'];
		}
		return $out;
	}

	/**
	 * Keep only the edited texts that differ from their default (the default can then improve in an update).
	 *
	 * @param array                 $texts    Submitted or saved texts (dialect key => text).
	 * @param array<string, string> $defaults Default text by dialect key.
	 * @return array<string, string>
	 */
	private static function clean_texts( array $texts, array $defaults ) {
		$out = array();
		foreach ( $texts as $key => $text ) {
			if ( ! is_string( $key ) || ! isset( $defaults[ $key ] ) || ! is_string( $text ) ) {
				continue;
			}
			$text = substr( sanitize_textarea_field( $text ), 0, Quick_Templates::MAX_LENGTH );
			if ( '' !== trim( $text ) && str_replace( "\r", '', $text ) !== $defaults[ $key ] ) {
				$out[ $key ] = $text;
			}
		}
		return $out;
	}

	/**
	 * Settings page HTML.
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'takeed-cod-order-confirmation' ) );
		}
		$s     = $this->all();
		$name  = self::OPTION;
		$langs = array(
			'ar' => __( 'Arabic', 'takeed-cod-order-confirmation' ),
			'fr' => __( 'French', 'takeed-cod-order-confirmation' ),
			'en' => __( 'English', 'takeed-cod-order-confirmation' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Takeed', 'takeed-cod-order-confirmation' ); ?></h1>
			<p>
				<?php esc_html_e( 'Webhook URL to paste in your Meta app (WhatsApp → Configuration):', 'takeed-cod-order-confirmation' ); ?>
				<code><?php echo esc_html( rest_url( Webhook_Controller::NS . Webhook_Controller::ROUTE ) ); ?></code>
			</p>
			<p>
				<?php if ( self::MODE_AUTO === $this->mode() ) : ?>
					<strong><?php esc_html_e( 'Mode: Auto (WhatsApp Cloud API).', 'takeed-cod-order-confirmation' ); ?></strong>
				<?php else : ?>
					<strong><?php esc_html_e( 'Mode: Quick Confirm (one WhatsApp click per order, no API). Fill in the API fields below only if you want Auto mode.', 'takeed-cod-order-confirmation' ); ?></strong>
				<?php endif; ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Quick_Admin::PAGE_QUEUE ) ); ?>"><?php esc_html_e( 'Open the Confirm queue', 'takeed-cod-order-confirmation' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( 'codcw' ); ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[_quick_form]" value="1" />
				<table class="form-table" role="presentation">
					<?php
					$this->row( 'access_token', __( 'Access token', 'takeed-cod-order-confirmation' ), 'password', '', __( 'Leave empty to keep the saved token.', 'takeed-cod-order-confirmation' ) );
					$this->row( 'phone_number_id', __( 'Phone number ID', 'takeed-cod-order-confirmation' ), 'text', $s['phone_number_id'] );
					$this->row( 'app_secret', __( 'App secret', 'takeed-cod-order-confirmation' ), 'password', '', __( 'Used to check that webhook calls come from Meta. Leave empty to keep the saved secret.', 'takeed-cod-order-confirmation' ) );
					$this->row( 'verify_token', __( 'Verify token', 'takeed-cod-order-confirmation' ), 'text', $s['verify_token'], __( 'Any secret word. Type the same word in the Meta app webhook settings.', 'takeed-cod-order-confirmation' ) );
					$this->row( 'template_confirm', __( 'Confirmation template name', 'takeed-cod-order-confirmation' ), 'text', $s['template_confirm'], __( 'Approved "utility" template. Variables: {{1}} first name, {{2}} order number, {{3}} order total.', 'takeed-cod-order-confirmation' ) );
					$this->row( 'template_reminder', __( 'Reminder template name', 'takeed-cod-order-confirmation' ), 'text', $s['template_reminder'], __( 'Approved "utility" template. Variables: {{1}} first name, {{2}} order number.', 'takeed-cod-order-confirmation' ) );
					$this->row( 'reminder_hours', __( 'Reminder after (hours)', 'takeed-cod-order-confirmation' ), 'number', (string) $s['reminder_hours'] );
					?>
					<tr>
						<th scope="row"><label for="codcw-language"><?php esc_html_e( 'Language', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<select id="codcw-language" name="<?php echo esc_attr( $name ); ?>[language]">
								<?php foreach ( $langs as $code => $label ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['language'], $code ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Language of the templates (must match the language approved in WhatsApp Manager) and of the follow-up messages.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-slip-language"><?php esc_html_e( 'Packing slip language', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<select id="codcw-slip-language" name="<?php echo esc_attr( $name ); ?>[slip_language]">
								<?php foreach ( $langs as $code => $label ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $s['slip_language'], $code ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Language of the printed COD packing slip (button on the order screen, bulk action in the order list). It does not depend on the language of your admin. Arabic slips are right-to-left.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
				</table>
				<h2><?php esc_html_e( 'Quick Confirm', 'takeed-cod-order-confirmation' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="codcw-qc-template"><?php esc_html_e( 'Message language / dialect', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<select id="codcw-qc-template" name="<?php echo esc_attr( $name ); ?>[qc_template]">
								<?php foreach ( Quick_Templates::defaults() as $key => $def ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( Quick_Templates::normalize_key( $s['qc_template'] ), $key ); ?>><?php echo esc_html( $def['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'The message the WhatsApp button prefills. Edit any of them below; leave a box as it is to keep the default.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Message texts', 'takeed-cod-order-confirmation' ); ?></th>
						<td>
							<?php foreach ( Quick_Templates::defaults() as $key => $def ) : ?>
								<details>
									<summary><?php echo esc_html( $def['label'] ); ?></summary>
									<textarea class="large-text" rows="6" maxlength="<?php echo esc_attr( (string) Quick_Templates::MAX_LENGTH ); ?>" dir="auto" name="<?php echo esc_attr( $name ); ?>[qc_templates][<?php echo esc_attr( $key ); ?>]"><?php echo esc_textarea( Quick_Templates::text( $key, $s['qc_templates'] ) ); ?></textarea>
								</details>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Placeholders: {first_name} {order_number} {total} {items} {store_name} {confirm_link} {cancel_link}', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-qc-followup"><?php esc_html_e( 'Follow-up after (hours)', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<input type="number" id="codcw-qc-followup" min="1" max="72" class="small-text" name="<?php echo esc_attr( $name ); ?>[qc_followup_hours]" value="<?php echo esc_attr( (string) $s['qc_followup_hours'] ); ?>" />
							<p class="description"><?php esc_html_e( 'A buyer who has not pressed a link this many hours after your message shows under "No reply yet" in the Confirm queue, with a button for one follow-up message. The same delay after the follow-up, you can mark the order "no reply".', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Follow-up texts', 'takeed-cod-order-confirmation' ); ?></th>
						<td>
							<?php foreach ( Quick_Templates::defaults() as $key => $def ) : ?>
								<details>
									<summary><?php echo esc_html( $def['label'] ); ?></summary>
									<textarea class="large-text" rows="5" maxlength="<?php echo esc_attr( (string) Quick_Templates::MAX_LENGTH ); ?>" dir="auto" name="<?php echo esc_attr( $name ); ?>[qc_reminders][<?php echo esc_attr( $key ); ?>]"><?php echo esc_textarea( Quick_Templates::reminder_text( $key, $s['qc_reminders'] ) ); ?></textarea>
								</details>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Sent with fresh confirm and cancel links. Same placeholders as the message.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-qc-expiry"><?php esc_html_e( 'Link validity (hours)', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td><input type="number" id="codcw-qc-expiry" min="1" max="720" class="small-text" name="<?php echo esc_attr( $name ); ?>[qc_expiry_hours]" value="<?php echo esc_attr( (string) $s['qc_expiry_hours'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="codcw-store-whatsapp"><?php esc_html_e( 'Store WhatsApp number', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<input type="text" id="codcw-store-whatsapp" class="regular-text" dir="ltr" inputmode="tel" name="<?php echo esc_attr( $name ); ?>[store_whatsapp]" value="<?php echo esc_attr( (string) $s['store_whatsapp'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Digits with the country code. Shown as a contact button on the page the buyer sees after a link click.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Thank-you page button', 'takeed-cod-order-confirmation' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[thankyou_button]" value="1" <?php checked( (int) $s['thankyou_button'], 1 ); ?> /> <?php esc_html_e( 'Show a "Confirm my order now" button on the order received page of cash-on-delivery orders.', 'takeed-cod-order-confirmation' ); ?></label>
						</td>
					</tr>
				</table>
				<h2><?php esc_html_e( 'Savings estimate', 'takeed-cod-order-confirmation' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="codcw-shipping-cost"><?php esc_html_e( 'Cost of one refused parcel', 'takeed-cod-order-confirmation' ); ?></label></th>
						<td>
							<input type="text" id="codcw-shipping-cost" class="small-text" dir="ltr" inputmode="decimal" name="<?php echo esc_attr( $name ); ?>[shipping_cost]" value="<?php echo esc_attr( (string) $s['shipping_cost'] ); ?>" />
							<input type="text" id="codcw-shipping-currency" class="small-text" dir="ltr" maxlength="3" aria-label="<?php esc_attr_e( 'Currency code', 'takeed-cod-order-confirmation' ); ?>" name="<?php echo esc_attr( $name ); ?>[shipping_currency]" value="<?php echo esc_attr( (string) $s['shipping_currency'] ); ?>" placeholder="<?php echo esc_attr( $this->shipping_currency() ); ?>" />
							<p class="description"><?php esc_html_e( 'Average round-trip shipping cost you pay when a buyer refuses a parcel, and its currency code (default: the store currency). Used for an ESTIMATE of the money saved by orders cancelled before shipping.', 'takeed-cod-order-confirmation' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * One input row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param string $type  Input type.
	 * @param string $value Value to show (secrets are never shown).
	 * @param string $help  Help text.
	 */
	private function row( $key, $label, $type, $value, $help = '' ) {
		$id    = 'codcw-' . str_replace( '_', '-', $key );
		$saved = in_array( $key, self::SECRETS, true ) && '' !== $this->get( $key );
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" class="regular-text"
					name="<?php echo esc_attr( self::OPTION . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $value ); ?>"
					<?php echo 'number' === $type ? 'min="1" max="72"' : ''; ?> autocomplete="off" />
				<?php if ( $saved ) : ?>
					<span class="description"><?php esc_html_e( '(saved)', 'takeed-cod-order-confirmation' ); ?></span>
				<?php endif; ?>
				<?php if ( '' !== $help ) : ?>
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
