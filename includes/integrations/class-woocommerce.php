<?php
/**
 * WooCommerce integration: a newsletter checkbox on the checkout.
 *
 * @package TheBlueEmail\Forms
 */

declare(strict_types=1);

namespace TheBlueEmail\Forms\Integrations;

use TheBlueEmail\Forms\Plugin;
use TheBlueEmail\Forms\Protection;
use TheBlueEmail\Forms\Relay;
use TheBlueEmail\Forms\Relay_Result;
use TheBlueEmail\Forms\Targets;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Sign me up for the newsletter" checkbox to the checkout, and
 * optionally to the cart. A buyer who ticks it is sent to the chosen
 * theblue.email form when the order is placed, with the billing email and
 * first name, and gets its confirmation email.
 *
 * The classic (shortcode) checkout shows the box where the owner chose. The
 * block checkout shows it under "Additional order information", the one place
 * WooCommerce lets a plugin add a field there without a build step.
 *
 * The box on the cart page cannot sign anybody up, there is no address yet:
 * tbef-woocommerce.js remembers the tick in the browser and ticks the box on
 * the checkout, where the buyer still sees it next to their address.
 *
 * Settings live under WooCommerce, Settings, Integration, theblue.email.
 */
final class WooCommerce {

	/** Where WC_Settings_API stores the settings (plugin_id '' + id + _settings). */
	public const OPTION = 'tbef_woocommerce_settings';

	/** The target name pages carry. One checkout, one target. */
	public const TARGET = 'wc-1';

	/** The checkbox on the classic checkout. */
	public const CHECKBOX = 'tbef_newsletter';

	/** The checkbox on the cart page. */
	public const CART_CHECKBOX = 'tbef_newsletter_cart';

	/** The additional checkout field on the block checkout. */
	public const FIELD_ID = 'tbef/newsletter';

	/** Order meta: set once the signup was accepted, so it is never sent twice. */
	public const META_SENT = '_tbef_newsletter';

	/** Order meta: the hand-off for a form under attack, shown once on the thank-you page. */
	public const META_CHALLENGE = '_tbef_challenge';

	/** The extension data namespace of the block checkout. */
	public const STORE_API_NAMESPACE = 'tbef';

	public const SCRIPT_HANDLE = 'tbef-woocommerce';

	/**
	 * Whether the box was ticked when the payment area was last drawn.
	 *
	 * @var bool
	 */
	private static bool $ticked = false;

	/**
	 * The work the block checkout sent with this request.
	 *
	 * @var array{hp: string, pow_salt: string, pow_nonce: string}
	 */
	private static array $block_work = array(
		'hp'        => '',
		'pow_salt'  => '',
		'pow_nonce' => '',
	);

	/**
	 * Called on plugins_loaded when WooCommerce is active. Reads no settings
	 * and translates nothing: the defaults carry translated texts, and
	 * translations may not load before init. The rest is wired on init.
	 */
	public static function boot(): void {
		add_filter( 'woocommerce_integrations', array( self::class, 'add_integration' ) );
		Targets::register( 'wc', array( self::class, 'form_key_for_target' ) );

		if ( did_action( 'init' ) ) {
			self::wire();
		} else {
			add_action( 'init', array( self::class, 'wire' ), 0 );
		}
	}

	/**
	 * Wire the checkout and the cart. Runs on init, priority 0, after
	 * WooCommerce's own init, which fires woocommerce_init.
	 */
	public static function wire(): void {
		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			return;
		}

		// Classic checkout.
		add_filter( 'woocommerce_form_field', array( self::class, 'after_email_field' ), 10, 2 );
		$position = self::positions()[ $settings['position'] ];
		if ( '' !== $position['hook'] ) {
			add_action( $position['hook'], array( self::class, 'render_checkout_box' ), $position['priority'] );
		}
		add_action( 'woocommerce_checkout_update_order_review', array( self::class, 'remember_review_state' ) );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'relay_classic' ), 10, 3 );

		// Block checkout.
		if ( did_action( 'woocommerce_init' ) ) {
			self::register_block_field();
		} else {
			add_action( 'woocommerce_init', array( self::class, 'register_block_field' ) );
		}
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_store_api' ) );
		}
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'capture_block_work' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'relay_blocks' ) );
		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'enqueue_for_block' ) );

		// Cart.
		$cart = self::cart_positions()[ $settings['cart'] ];
		if ( '' !== $cart['hook'] ) {
			add_action( $cart['hook'], array( self::class, 'render_cart_box' ), $cart['priority'] );
			add_filter( 'render_block_woocommerce/cart', array( self::class, 'after_cart_block' ) );
		}

		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_for_classic' ) );
		add_action( 'woocommerce_thankyou', array( self::class, 'render_challenge' ), 5 );
	}

	/**
	 * Add the settings screen.
	 *
	 * @param array<int, string> $integrations Integration class names.
	 * @return array<int, string>
	 */
	public static function add_integration( $integrations ): array {
		$integrations   = is_array( $integrations ) ? $integrations : array();
		$integrations[] = WooCommerce_Integration::class;

		return $integrations;
	}

	// ------------------------------------------------------------------
	// Settings
	// ------------------------------------------------------------------

	/**
	 * Where the box can go on the classic checkout. after_email has no hook:
	 * it follows the email field through the woocommerce_form_field filter.
	 *
	 * @return array<string, array{hook: string, priority: int, label: string}>
	 */
	public static function positions(): array {
		return array(
			'after_email'       => array(
				'hook'     => '',
				'priority' => 10,
				'label'    => __( 'Under the email address', 'theblue-email-forms' ),
			),
			'after_billing'     => array(
				'hook'     => 'woocommerce_after_checkout_billing_form',
				'priority' => 10,
				'label'    => __( 'After the billing details', 'theblue-email-forms' ),
			),
			'after_order_notes' => array(
				'hook'     => 'woocommerce_after_order_notes',
				'priority' => 10,
				'label'    => __( 'After the order notes', 'theblue-email-forms' ),
			),
			'before_payment'    => array(
				'hook'     => 'woocommerce_review_order_before_payment',
				'priority' => 10,
				'label'    => __( 'Before the payment methods', 'theblue-email-forms' ),
			),
			'before_submit'     => array(
				'hook'     => 'woocommerce_review_order_before_submit',
				'priority' => 10,
				'label'    => __( 'Above the Place order button', 'theblue-email-forms' ),
			),
			'after_submit'      => array(
				'hook'     => 'woocommerce_review_order_after_submit',
				'priority' => 10,
				'label'    => __( 'Below the Place order button', 'theblue-email-forms' ),
			),
		);
	}

	/**
	 * Where the box can go on the classic cart page. On the block cart it
	 * goes below the cart whichever is chosen.
	 *
	 * @return array<string, array{hook: string, priority: int, label: string}>
	 */
	public static function cart_positions(): array {
		return array(
			'none'                   => array(
				'hook'     => '',
				'priority' => 10,
				'label'    => __( 'Not on the cart page', 'theblue-email-forms' ),
			),
			'before_checkout_button' => array(
				'hook'     => 'woocommerce_proceed_to_checkout',
				'priority' => 5,
				'label'    => __( 'Above the Proceed to checkout button', 'theblue-email-forms' ),
			),
			'after_checkout_button'  => array(
				'hook'     => 'woocommerce_proceed_to_checkout',
				'priority' => 30,
				'label'    => __( 'Below the Proceed to checkout button', 'theblue-email-forms' ),
			),
			'after_cart_table'       => array(
				'hook'     => 'woocommerce_after_cart_table',
				'priority' => 10,
				'label'    => __( 'Below the cart table', 'theblue-email-forms' ),
			),
		);
	}

	/**
	 * The defaults.
	 *
	 * @return array{enabled: bool, form: string, label: string, description: string, position: string, cart: string}
	 */
	public static function defaults(): array {
		return array(
			'enabled'     => false,
			'form'        => '',
			'label'       => __( 'Sign me up for the newsletter', 'theblue-email-forms' ),
			'description' => '',
			'position'    => 'after_email',
			'cart'        => 'none',
		);
	}

	/**
	 * The defaults the settings screen saves. The texts stay empty, so the
	 * built-in ones are shown in each visitor's language; a text the owner
	 * types is translated with WPML or Polylang (see wpml-config.xml).
	 *
	 * @return array{enabled: bool, form: string, label: string, description: string, position: string, cart: string}
	 */
	public static function defaults_to_store(): array {
		return array(
			'label'       => '',
			'description' => '',
		) + self::defaults();
	}

	/**
	 * The settings, validated as they are read.
	 *
	 * @return array{enabled: bool, form: string, label: string, description: string, position: string, cart: string}
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );

		return self::clean( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Validate settings as stored by WC_Settings_API.
	 *
	 * @param array<string, mixed> $raw Raw settings.
	 * @return array{enabled: bool, form: string, label: string, description: string, position: string, cart: string}
	 */
	public static function clean( array $raw ): array {
		$d    = self::defaults();
		$form = is_string( $raw['form'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{12}\z/', $raw['form'] ) ? $raw['form'] : '';
		$text = static function ( $v, int $max ): string {
			if ( ! is_string( $v ) ) {
				return '';
			}
			return trim( mb_substr( wp_kses( trim( $v ), self::allowed_text_html() ), 0, $max ) );
		};
		$pick = static fn( $v, array $allowed, string $fallback ): string => is_string( $v ) && isset( $allowed[ $v ] ) ? $v : $fallback;

		$label = $text( $raw['label'] ?? null, 500 );

		return array(
			'enabled'     => 'yes' === ( $raw['enabled'] ?? null ) && '' !== $form,
			'form'        => $form,
			'label'       => '' === $label ? $d['label'] : $label,
			'description' => $text( $raw['description'] ?? null, 1000 ),
			'position'    => $pick( $raw['position'] ?? null, self::positions(), $d['position'] ),
			'cart'        => $pick( $raw['cart'] ?? null, self::cart_positions(), $d['cart'] ),
		);
	}

	/**
	 * What the label and description may contain: a link to the privacy
	 * policy, and emphasis.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_text_html(): array {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'strong' => array(),
			'em'     => array(),
		);
	}

	/**
	 * The theblue.email form the checkout sends to, '' when off.
	 *
	 * @param int $id Always 1: there is one checkout.
	 */
	public static function form_key_for_target( int $id ): string {
		$settings = self::settings();

		return 1 === $id && $settings['enabled'] ? $settings['form'] : '';
	}

	// ------------------------------------------------------------------
	// Classic checkout and cart
	// ------------------------------------------------------------------

	/**
	 * The checkbox.
	 *
	 * @param bool $checked Ticked.
	 */
	public static function checkout_box_html( bool $checked ): string {
		return self::box_html( self::CHECKBOX, 'tbef-wc-optin', $checked );
	}

	/**
	 * The cart page checkbox. Not sent anywhere: the script carries it to the checkout.
	 */
	public static function cart_box_html(): string {
		return self::box_html( self::CART_CHECKBOX, 'tbef-wc-optin tbef-wc-optin--cart', false );
	}

	/**
	 * A checkbox styled like WooCommerce's own.
	 *
	 * @param string $name    Field name and id.
	 * @param string $classes Wrapper classes.
	 * @param bool   $checked Ticked.
	 */
	private static function box_html( string $name, string $classes, bool $checked ): string {
		$settings = self::settings();
		$html     = sprintf(
			'<p class="form-row form-row-wide %1$s" id="%2$s_field"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" for="%2$s"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="%2$s" id="%2$s" value="1"%3$s> <span>%4$s</span></label>',
			esc_attr( $classes ),
			esc_attr( $name ),
			$checked ? ' checked="checked"' : '',
			wp_kses( $settings['label'], self::allowed_text_html() )
		);

		if ( '' !== $settings['description'] ) {
			$html .= '<small class="tbef-wc-optin__description" style="display:block">' . wp_kses( $settings['description'], self::allowed_text_html() ) . '</small>';
		}

		return $html . '</p>';
	}

	/**
	 * What box_html() may print, for wp_kses() at the echo.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_box_html(): array {
		return self::allowed_text_html() + array(
			'p'     => array(
				'class' => true,
				'id'    => true,
			),
			'label' => array(
				'class' => true,
				'for'   => true,
			),
			'input' => array(
				'type'    => true,
				'class'   => true,
				'name'    => true,
				'id'      => true,
				'value'   => true,
				'checked' => true,
			),
			'span'  => array(),
			'small' => array(
				'class' => true,
				'style' => true,
			),
			'div'   => array( 'class' => true ),
		);
	}

	/**
	 * Whether this is the checkout itself, not an endpoint such as order-pay.
	 */
	private static function on_checkout(): bool {
		return function_exists( 'is_checkout' ) && is_checkout()
			&& function_exists( 'is_wc_endpoint_url' ) && ! is_wc_endpoint_url();
	}

	/**
	 * Follow the email field with the protection fields, and with the box
	 * when it goes under the address.
	 *
	 * @param string $field The field's markup.
	 * @param string $key   The field's key.
	 */
	public static function after_email_field( $field, $key ): string {
		$field = (string) $field;
		if ( 'billing_email' !== $key || ! self::on_checkout() ) {
			return $field;
		}

		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			return $field;
		}

		$box = 'after_email' === $settings['position'] ? self::checkout_box_html( false ) : '';

		return $field . $box . Protection::fields(
			array(
				array(
					'target'        => self::TARGET,
					'email_field'   => 'billing_email',
					'consent_field' => self::CHECKBOX,
				),
			)
		);
	}

	/**
	 * Print the box at the chosen hook.
	 */
	public static function render_checkout_box(): void {
		if ( ! self::on_checkout() && ! wp_doing_ajax() ) {
			return;
		}

		echo wp_kses( self::checkout_box_html( self::ticked_before() ), self::allowed_box_html() );
	}

	/**
	 * Print the box on the classic cart page.
	 */
	public static function render_cart_box(): void {
		echo wp_kses( self::cart_box_html(), self::allowed_box_html() );
	}

	/**
	 * The block cart is drawn in the browser: the box goes below it, as
	 * plain markup the script looks after.
	 *
	 * @param string $content The cart block's markup.
	 */
	public static function after_cart_block( $content ): string {
		$content  = (string) $content;
		$settings = self::settings();

		if ( ! $settings['enabled'] || 'none' === $settings['cart'] ) {
			return $content;
		}

		self::enqueue();

		return $content . '<div class="tbef-wc-optin-cart">' . self::cart_box_html() . '</div>';
	}

	/**
	 * The payment area is drawn again whenever the totals change, and the
	 * box with it when it sits there: keep its tick. WooCommerce checked the
	 * update-order-review nonce before this action.
	 *
	 * @param string $post_data The checkout form, URL-encoded.
	 */
	public static function remember_review_state( $post_data ): void {
		$vars = array();
		parse_str( is_string( $post_data ) ? $post_data : '', $vars );

		self::$ticked = isset( $vars[ self::CHECKBOX ] ) && '1' === $vars[ self::CHECKBOX ];
	}

	/**
	 * Whether the box was ticked before the payment area was redrawn.
	 */
	public static function ticked_before(): bool {
		return self::$ticked;
	}

	/**
	 * Whether the classic checkout posted the box ticked.
	 */
	public static function posted_consent(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies its woocommerce-process_checkout nonce before woocommerce_checkout_order_processed.
		return isset( $_POST[ self::CHECKBOX ] ) && is_string( $_POST[ self::CHECKBOX ] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST[ self::CHECKBOX ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Send a classic checkout order.
	 *
	 * @param int                  $order_id    The order id.
	 * @param array<string, mixed> $posted_data The checkout data.
	 * @param \WC_Order|mixed      $order       The order.
	 */
	public static function relay_classic( $order_id, $posted_data, $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		self::relay_safely( $order, self::posted_consent(), Protection::posted( self::TARGET ) );
	}

	// ------------------------------------------------------------------
	// Block checkout
	// ------------------------------------------------------------------

	/**
	 * The checkbox under "Additional order information". Shown only on the
	 * checkout itself and the order screen in the admin; the buyer's choice
	 * is kept with the order, which is the record of their consent.
	 */
	public static function register_block_field(): void {
		$settings = self::settings();
		if ( ! $settings['enabled'] || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		$label = wp_strip_all_tags( $settings['label'] );

		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => self::FIELD_ID,
					'label'                      => $label,
					'optionalLabel'              => $label,
					'location'                   => 'order',
					'type'                       => 'checkbox',
					'required'                   => false,
					'show_in_order_confirmation' => false,
				)
			);
		} catch ( \Throwable $e ) {
			// Another plugin took the id, or WooCommerce refused the field: the
			// classic checkout still works, the block checkout shows no box.
			return;
		}
	}

	/**
	 * Accept the solved work as extension data of the checkout request.
	 */
	public static function register_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'checkout',
				'namespace'       => self::STORE_API_NAMESPACE,
				'schema_callback' => static fn(): array => array(
					'salt'  => array(
						'description' => 'Proof-of-work salt from theblue.email.',
						'type'        => array( 'string', 'null' ),
						'context'     => array(),
					),
					'nonce' => array(
						'description' => 'Proof-of-work answer found by the browser.',
						'type'        => array( 'string', 'null' ),
						'context'     => array(),
					),
				),
			)
		);
	}

	/**
	 * Keep the work the block checkout sent, for relay_blocks().
	 *
	 * @param \WC_Order|mixed        $order   The order.
	 * @param \WP_REST_Request|mixed $request The Store API request.
	 */
	public static function capture_block_work( $order, $request ): void {
		$extensions = $request instanceof \WP_REST_Request ? $request->get_param( 'extensions' ) : null;

		self::$block_work = self::work_from_extension( is_array( $extensions ) ? ( $extensions[ self::STORE_API_NAMESPACE ] ?? null ) : null );
	}

	/**
	 * The work from the extension data, malformed parts dropped.
	 *
	 * @param mixed $data The tbef extension data.
	 * @return array{hp: string, pow_salt: string, pow_nonce: string}
	 */
	public static function work_from_extension( $data ): array {
		$salt  = is_array( $data ) && is_string( $data['salt'] ?? null ) ? $data['salt'] : '';
		$nonce = is_array( $data ) && is_string( $data['nonce'] ?? null ) ? $data['nonce'] : '';

		return array( 'hp' => '' ) + Protection::clean_work( $salt, $nonce );
	}

	/**
	 * Whether the block checkout box was ticked, as WooCommerce stored it.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function block_consent( \WC_Order $order ): bool {
		return '1' === (string) $order->get_meta( '_wc_other/' . self::FIELD_ID );
	}

	/**
	 * Send a block checkout order.
	 *
	 * @param \WC_Order|mixed $order The order.
	 */
	public static function relay_blocks( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		self::relay_safely( $order, self::block_consent( $order ), self::$block_work );
	}

	/**
	 * Load the script with the block checkout.
	 *
	 * @param string $content The block's markup.
	 */
	public static function enqueue_for_block( $content ): string {
		self::enqueue();

		return (string) $content;
	}

	// ------------------------------------------------------------------
	// Sending
	// ------------------------------------------------------------------

	/**
	 * Send, and never let a failure here stop the order.
	 *
	 * @param \WC_Order                                              $order   The order.
	 * @param bool                                                   $consent The box was ticked.
	 * @param array{hp: string, pow_salt: string, pow_nonce: string} $work    What the browser sent.
	 */
	private static function relay_safely( \WC_Order $order, bool $consent, array $work ): void {
		try {
			self::relay_order( Plugin::instance()->relay(), $order, $consent, $work );
		} catch ( \Throwable $e ) {
			Plugin::instance()->log()->add( 'woocommerce', self::label( $order ), $order->get_billing_email(), 'refused', 'tbef_error' );
		}
	}

	/**
	 * Send one order's buyer to theblue.email, once.
	 *
	 * @param Relay                $relay   The relay.
	 * @param \WC_Order            $order   The order.
	 * @param bool                 $consent The box was ticked.
	 * @param array<string, mixed> $work    hp, pow_salt and pow_nonce as the browser sent them.
	 * @return Relay_Result|null Null when nothing was tried.
	 */
	public static function relay_order( Relay $relay, \WC_Order $order, bool $consent, array $work ): ?Relay_Result {
		$settings = self::settings();
		if ( ! $settings['enabled'] || 'subscribed' === (string) $order->get_meta( self::META_SENT ) ) {
			return null;
		}

		$result = $relay->submit(
			'woocommerce',
			self::label( $order ),
			$settings['form'],
			array(
				'consent'    => $consent,
				'email'      => $order->get_billing_email(),
				'first_name' => $order->get_billing_first_name(),
				'hp'         => (string) ( $work['hp'] ?? '' ),
				'pow_salt'   => (string) ( $work['pow_salt'] ?? '' ),
				'pow_nonce'  => (string) ( $work['pow_nonce'] ?? '' ),
				'page_url'   => wc_get_checkout_url(),
			)
		);

		if ( 'skipped' === $result->outcome ) {
			return $result;
		}

		if ( $result->is_subscribed() ) {
			$order->update_meta_data( self::META_SENT, 'subscribed' );
			$order->delete_meta_data( self::META_CHALLENGE );
			$order->add_order_note( __( 'Newsletter: sent to theblue.email. The confirmation email is on its way.', 'theblue-email-forms' ) );
		} else {
			/* translators: 1: reason code, 2: message from theblue.email. */
			$order->add_order_note( trim( sprintf( __( 'Newsletter: not sent to theblue.email (%1$s). %2$s', 'theblue-email-forms' ), $result->code, $result->message ) ) );

			if ( null !== $result->challenge && 0 === strpos( (string) ( $result->challenge['url'] ?? '' ), TBEF_PLATFORM_URL . '/' ) ) {
				$challenge = array_map( 'strval', array_filter( $result->challenge, 'is_scalar' ) ) + array( 'message' => $result->message );
				$order->update_meta_data( self::META_CHALLENGE, (string) wp_json_encode( $challenge ) );
			}
		}

		$order->save();

		return $result;
	}

	/**
	 * How the activity log names an order.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function label( \WC_Order $order ): string {
		/* translators: %s: order number. */
		return sprintf( __( 'Order %s', 'theblue-email-forms' ), $order->get_order_number() );
	}

	/**
	 * When the form is under attack, theblue.email asks the buyer to finish
	 * on its own page. The thank-you page carries the button, once.
	 *
	 * @param int|mixed $order_id The order id.
	 */
	public static function render_challenge( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$c = json_decode( (string) $order->get_meta( self::META_CHALLENGE ), true );
		if ( ! is_array( $c ) || 0 !== strpos( (string) ( $c['url'] ?? '' ), TBEF_PLATFORM_URL . '/' ) ) {
			return;
		}

		$order->delete_meta_data( self::META_CHALLENGE );
		$order->save();

		printf(
			'<div class="tbef-challenge"><p>%1$s</p><form method="post" action="%2$s" target="_blank" rel="noopener"><input type="hidden" name="t" value="%3$s"><button type="submit" class="button tbef-challenge__button">%4$s</button></form><p>%5$s</p></div>',
			esc_html( (string) ( $c['message'] ?? '' ) ),
			esc_url( (string) $c['url'] ),
			esc_attr( (string) ( $c['token'] ?? '' ) ),
			esc_html( (string) ( $c['button'] ?? __( 'Continue', 'theblue-email-forms' ) ) ),
			esc_html( (string) ( $c['note'] ?? '' ) )
		);
	}

	// ------------------------------------------------------------------
	// Script
	// ------------------------------------------------------------------

	/**
	 * Load the script on the classic cart and checkout.
	 */
	public static function enqueue_for_classic(): void {
		$settings = self::settings();
		$on_cart  = function_exists( 'is_cart' ) && is_cart() && 'none' !== $settings['cart'];

		if ( $on_cart || self::on_checkout() ) {
			self::enqueue();
		}
	}

	/**
	 * Load tbef-woocommerce.js: the cart tick carried to the checkout, and
	 * the proof of work on the block checkout. tbef-protect.js does the work.
	 */
	public static function enqueue(): void {
		if ( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ) ) {
			return;
		}

		Protection::enqueue();

		wp_register_script(
			self::SCRIPT_HANDLE,
			TBEF_URL . 'assets/js/tbef-woocommerce.js',
			array( Protection::SCRIPT_HANDLE ),
			TBEF_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.tbefWoo = ' . wp_json_encode(
				array(
					'target'   => self::TARGET,
					'checkbox' => self::CHECKBOX,
					'cart'     => self::CART_CHECKBOX,
					'field'    => self::FIELD_ID,
					'ns'       => self::STORE_API_NAMESPACE,
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}

	/**
	 * Forget the per-request state (tests).
	 */
	public static function reset(): void {
		self::$ticked     = false;
		self::$block_work = array(
			'hp'        => '',
			'pow_salt'  => '',
			'pow_nonce' => '',
		);
	}
}
