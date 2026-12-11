<?php
/**
 * WooCommerce, Settings, Integration, theblue.email.
 *
 * @package TheBlueEmail\Forms
 */

declare(strict_types=1);

namespace TheBlueEmail\Forms\Integrations;

use TheBlueEmail\Forms\Plugin;
use TheBlueEmail\Forms\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * The newsletter checkbox settings. WooCommerce draws the screen, checks its
 * nonce and the manage_woocommerce capability, and saves the values to
 * tbef_woocommerce_settings; WooCommerce::settings() validates them again
 * whenever they are read. Loaded only through the woocommerce_integrations
 * filter, so WC_Integration exists.
 */
class WooCommerce_Integration extends \WC_Integration {

	/**
	 * Set up the screen.
	 */
	public function __construct() {
		$this->id                 = 'tbef_woocommerce';
		$this->plugin_id          = '';
		$this->method_title       = __( 'theblue.email', 'theblue-email-forms' );
		$this->method_description = __( 'A newsletter checkbox on the checkout. A buyer who ticks it is sent to a theblue.email form when the order is placed and joins its list once they confirm by email. The order goes through whatever happens to the signup.', 'theblue-email-forms' );

		$this->init_form_fields();
		$this->init_settings();

		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'save' ) );
	}

	/**
	 * Save the screen. WooCommerce has checked its nonce and the capability.
	 */
	public function save(): void {
		$this->process_admin_options();
	}

	/**
	 * The fields.
	 */
	public function init_form_fields(): void {
		$plugin    = Plugin::instance();
		$connected = $plugin->connection()->is_connected();
		$forms     = array( '' => __( 'Choose a form', 'theblue-email-forms' ) );

		if ( $connected ) {
			$plugin->forms()->refresh_if_stale();
			foreach ( $plugin->forms()->all() as $form ) {
				$name = (string) $form['name'];
				if ( 'active' !== $form['status'] ) {
					/* translators: %s: form name. */
					$name = sprintf( __( '%s (draft)', 'theblue-email-forms' ), $name );
				}
				$forms[ (string) $form['public_key'] ] = $name;
			}
		}

		$positions = array_map( static fn( array $p ): string => $p['label'], WooCommerce::positions() );
		$cart      = array_map( static fn( array $p ): string => $p['label'], WooCommerce::cart_positions() );
		$defaults  = WooCommerce::defaults_to_store();
		$builtin   = WooCommerce::defaults();

		$this->form_fields = array(
			'enabled'     => array(
				'title'       => __( 'Newsletter checkbox', 'theblue-email-forms' ),
				'type'        => 'checkbox',
				'label'       => __( 'Show the checkbox and send the buyers who tick it to theblue.email', 'theblue-email-forms' ),
				'default'     => 'no',
				'description' => $connected ? '' : sprintf(
					/* translators: %s: link to the plugin's settings page. */
					esc_html__( 'Connect this site to theblue.email first: %s', 'theblue-email-forms' ),
					'<a href="' . esc_url( Settings_Page::url() ) . '">' . esc_html__( 'theblue.email settings', 'theblue-email-forms' ) . '</a>'
				),
			),
			'form'        => array(
				'title'       => __( 'theblue.email form', 'theblue-email-forms' ),
				'type'        => 'select',
				'options'     => $forms,
				'default'     => '',
				'description' => __( 'Buyers join this form\'s list and get its confirmation email. It must be live.', 'theblue-email-forms' ),
			),
			'label'       => array(
				'title'       => __( 'Checkbox text', 'theblue-email-forms' ),
				'type'        => 'text',
				'default'     => $defaults['label'],
				'placeholder' => $builtin['label'],
				'description' => __( 'A link and bold or italic text are allowed, e.g. to your privacy policy. The block checkout shows the text without links. Leave it empty to show the text above in each visitor\'s language. On a multilingual site, translate your own text in WPML (String Translation) or Polylang (Languages, Translations).', 'theblue-email-forms' ),
				'css'         => 'width: 100%; max-width: 40em;',
			),
			'description' => array(
				'title'       => __( 'Text under the checkbox', 'theblue-email-forms' ),
				'type'        => 'textarea',
				'default'     => $defaults['description'],
				'description' => __( 'Optional, e.g. "Unsubscribe at any time." Shown on the classic checkout and the cart page. Translated like the checkbox text.', 'theblue-email-forms' ),
				'css'         => 'width: 100%; max-width: 40em;',
			),
			'position'    => array(
				'title'       => __( 'Place on the checkout', 'theblue-email-forms' ),
				'type'        => 'select',
				'options'     => $positions,
				'default'     => $defaults['position'],
				'description' => __( 'For the classic checkout. The block checkout shows the checkbox under "Additional order information", above the Place order button.', 'theblue-email-forms' ),
			),
			'cart'        => array(
				'title'       => __( 'Place on the cart page', 'theblue-email-forms' ),
				'type'        => 'select',
				'options'     => $cart,
				'default'     => $defaults['cart'],
				'description' => __( 'A tick on the cart page is carried to the checkout, where the box shows ticked next to the buyer\'s address. The block cart shows it below the cart.', 'theblue-email-forms' ),
			),
		);
	}
}
