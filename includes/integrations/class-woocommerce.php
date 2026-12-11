<?php
/**
 * WooCommerce integration: newsletter checkboxes on the checkout.
 *
 * @package TheBlueEmail\Forms
 */

declare(strict_types=1);

namespace TheBlueEmail\Forms\Integrations;

use TheBlueEmail\Forms\Plugin;
use TheBlueEmail\Forms\Protection;
use TheBlueEmail\Forms\Targets;

defined( 'ABSPATH' ) || exit;

/**
 * Up to five opt-in checkboxes on the WooCommerce checkout, each with its own
 * text and its own theblue.email form. When a customer places an order with a
 * box ticked, the billing address and first name are sent to that form, which
 * sends its confirmation email: nobody joins a list without confirming.
 *
 * Both checkouts are covered:
 *
 *  - the classic (shortcode) checkout, with WooCommerce checkout fields and
 *    the same honeypot and proof-of-work fields as Gravity Forms and Contact
 *    Form 7 forms;
 *  - the Checkout block (WooCommerce 8.9 or later), with additional checkout
 *    fields, and the proof of work passed as Store API extension data by
 *    tbef-wc-blocks.js.
 *
 * Checkboxes are never ticked in advance: a pre-ticked box is not consent.
 * The order goes through whatever happens to the signup, and the outcome is
 * added to the order as a note.
 */
final class WooCommerce {

	/** The settings. */
	public const OPTION = 'tbef_woocommerce';

	/** The most checkboxes the checkout can show. */
	public const MAX = 5;

	/** Classic checkout field names: tbef_newsletter_1 and so on. */
	public const CLASSIC_PREFIX = 'tbef_newsletter_';

	/** Checkout block field ids: tbef/newsletter-1 and so on. */
	public const BLOCK_PREFIX = 'tbef/newsletter-';

	/** Store API extension namespace for the proof of work. */
	public const STORE_NAMESPACE = 'tbef';

	/** Order meta: the signups were sent; an order is never sent twice. */
	public const META_DONE = '_tbef_relayed';

	/** Order meta: the Turnstile hand-off, shown once on the thank-you page. */
	public const META_CHALLENGE = '_tbef_challenge';

	/** The script for the Checkout block. */
	public const BLOCKS_HANDLE = 'tbef-wc-blocks';

	/**
	 * What the Checkout block posted, by order id, until the order is processed
	 * in the same request.
	 *
	 * @var array<int, array{hp: string, pow: array<string, array{salt: string, nonce: string}>}>
	 */
	private static array $block_posted = array();

	/**
	 * Wire everything. Called on plugins_loaded when WooCommerce is active.
	 */
	public static function boot(): void {
		Targets::register( 'wc', array( self::class, 'form_key_for_checkbox' ) );

		// Classic checkout.
		add_filter( 'woocommerce_checkout_fields', array( self::class, 'classic_fields' ) );
		add_filter( 'woocommerce_form_field_checkbox', array( self::class, 'classic_field_html' ), 10, 2 );
		add_action( 'woocommerce_checkout_after_customer_details', array( self::class, 'classic_protection' ) );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'classic_order_processed' ), 10, 3 );

		// Checkout block.
		if ( did_action( 'woocommerce_init' ) ) {
			self::register_block_fields();
		} else {
			add_action( 'woocommerce_init', array( self::class, 'register_block_fields' ) );
		}
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api_data();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_store_api_data' ) );
		}
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_block_script' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'block_remember' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'block_order_processed' ) );

		// Both.
		add_action( 'woocommerce_thankyou', array( self::class, 'thankyou_challenge' ), 5 );
	}

	/**
	 * Tell WooCommerce this plugin works with its order tables (HPOS) and the
	 * Checkout block. Runs on before_woocommerce_init.
	 */
	public static function declare_compatibility(): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TBEF_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TBEF_FILE, true );
	}

	// ------------------------------------------------------------------
	// Settings
	// ------------------------------------------------------------------

	/**
	 * The defaults.
	 *
	 * @return array{position: string, checkboxes: array<int, array{form: string, label: string}>}
	 */
	public static function defaults(): array {
		return array(
			'position'   => 'order',
			'checkboxes' => array(),
		);
	}

	/**
	 * Where a checkbox can go: under the email address, or with the order notes.
	 *
	 * @return array<string, string>
	 */
	public static function positions(): array {
		return array(
			'order'   => __( 'Below the order notes (Additional information)', 'theblue-email-forms' ),
			'contact' => __( 'Below the email address', 'theblue-email-forms' ),
		);
	}

	/**
	 * The text a checkbox shows when none is set.
	 */
	public static function default_label(): string {
		return __( 'Send me the newsletter', 'theblue-email-forms' );
	}

	/**
	 * The stored settings, checked.
	 *
	 * @return array{position: string, checkboxes: array<int, array{form: string, label: string}>}
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );

		return self::clean( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Validate settings as submitted or stored. A checkbox without a form is
	 * dropped; one without text gets the default text.
	 *
	 * @param array<string, mixed> $raw Raw settings.
	 * @return array{position: string, checkboxes: array<int, array{form: string, label: string}>}
	 */
	public static function clean( array $raw ): array {
		$position = is_string( $raw['position'] ?? null ) && array_key_exists( $raw['position'], self::positions() ) ? $raw['position'] : self::defaults()['position'];

		$checkboxes = array();
		foreach ( is_array( $raw['checkboxes'] ?? null ) ? $raw['checkboxes'] : array() as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['form'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{12}\z/', $row['form'] ) ) {
				continue;
			}

			$label = is_string( $row['label'] ?? null ) ? trim( sanitize_text_field( $row['label'] ) ) : '';

			$checkboxes[] = array(
				'form'  => $row['form'],
				'label' => '' === $label ? self::default_label() : mb_substr( $label, 0, 250 ),
			);

			if ( count( $checkboxes ) >= self::MAX ) {
				break;
			}
		}

		return array(
			'position'   => $position,
			'checkboxes' => $checkboxes,
		);
	}

	/**
	 * Save the settings posted from the theblue.email page. The caller has
	 * checked the nonce and the capability.
	 */
	public static function save_from_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page::guard() checks the nonce and the capability before this runs.
		$raw = array( 'checkboxes' => array() );

		if ( isset( $_POST['tbef_wc']['position'] ) && is_string( $_POST['tbef_wc']['position'] ) ) {
			$raw['position'] = sanitize_key( wp_unslash( $_POST['tbef_wc']['position'] ) );
		}

		// Only the known keys of the known rows are read, each one sanitized as
		// it is read; clean() then checks each value against what it may be.
		for ( $i = 0; $i < self::MAX; $i++ ) {
			$form  = isset( $_POST['tbef_wc']['checkboxes'][ $i ]['form'] ) && is_string( $_POST['tbef_wc']['checkboxes'][ $i ]['form'] )
				? sanitize_key( wp_unslash( $_POST['tbef_wc']['checkboxes'][ $i ]['form'] ) )
				: '';
			$label = isset( $_POST['tbef_wc']['checkboxes'][ $i ]['label'] ) && is_string( $_POST['tbef_wc']['checkboxes'][ $i ]['label'] )
				? sanitize_text_field( wp_unslash( $_POST['tbef_wc']['checkboxes'][ $i ]['label'] ) )
				: '';

			$raw['checkboxes'][] = array(
				'form'  => $form,
				'label' => $label,
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		update_option( self::OPTION, self::clean( $raw ), false );
	}

	/**
	 * The checkboxes the checkout shows: none while the site is not connected.
	 *
	 * @return array<int, array{form: string, label: string}> Keyed from 1.
	 */
	public static function active_checkboxes(): array {
		if ( ! Plugin::instance()->connection()->is_connected() ) {
			return array();
		}

		$active = array();
		foreach ( self::settings()['checkboxes'] as $i => $checkbox ) {
			$active[ $i + 1 ] = $checkbox;
		}

		return $active;
	}

	/**
	 * The theblue.email form a checkbox sends to, '' when there is none.
	 *
	 * @param int $number The checkbox, from 1.
	 */
	public static function form_key_for_checkbox( int $number ): string {
		return self::active_checkboxes()[ $number ]['form'] ?? '';
	}

	/**
	 * Whether this WooCommerce can add fields to the Checkout block.
	 */
	public static function supports_block_checkout(): bool {
		return function_exists( 'woocommerce_register_additional_checkout_field' );
	}

	// ------------------------------------------------------------------
	// Classic checkout
	// ------------------------------------------------------------------

	/**
	 * Add the checkboxes to the classic checkout.
	 *
	 * @param array<string, mixed> $fields The checkout fields by group.
	 * @return array<string, mixed>
	 */
	public static function classic_fields( $fields ): array {
		$fields = is_array( $fields ) ? $fields : array();

		$checkboxes = self::active_checkboxes();
		if ( array() === $checkboxes ) {
			return $fields;
		}

		$contact = 'contact' === self::settings()['position'];
		$group   = $contact ? 'billing' : 'order';

		foreach ( $checkboxes as $number => $checkbox ) {
			$fields[ $group ][ self::CLASSIC_PREFIX . $number ] = array(
				'type'     => 'checkbox',
				'label'    => esc_html( $checkbox['label'] ),
				'required' => false,
				'default'  => 0,
				'class'    => array( 'form-row-wide', 'tbef-newsletter' ),
				// The billing email is 110; the order notes have none.
				'priority' => ( $contact ? 115 : 200 ) + $number,
			);
		}

		return $fields;
	}

	/**
	 * No "(optional)" after a newsletter checkbox: a checkbox is optional by nature.
	 *
	 * @param string $field The field's markup.
	 * @param string $key   The field's name.
	 */
	public static function classic_field_html( $field, $key ): string {
		$field = (string) $field;

		if ( ! is_string( $key ) || 0 !== strpos( $key, self::CLASSIC_PREFIX ) ) {
			return $field;
		}

		return (string) preg_replace( '#\s*<span class="optional">.*?</span>#s', '', $field );
	}

	/**
	 * The honeypot and proof-of-work fields, inside the checkout form but
	 * outside the part WooCommerce reloads when the order review changes.
	 */
	public static function classic_protection(): void {
		$targets = array();
		foreach ( array_keys( self::active_checkboxes() ) as $number ) {
			$targets[] = array(
				'target'      => 'wc-' . $number,
				'email_field' => 'billing_email',
			);
		}

		if ( array() !== $targets ) {
			echo Protection::fields( $targets ); // phpcs:ignore WordPress.Security.EscapingOutput.OutputNotEscaped -- Protection::fields() escapes every attribute it prints.
		}
	}

	/**
	 * Send the ticked checkboxes of a classic checkout order.
	 *
	 * @param int                  $order_id    The order id.
	 * @param array<string, mixed> $posted_data What WooCommerce read from the checkout.
	 * @param mixed                $order       The order.
	 */
	public static function classic_order_processed( $order_id, $posted_data, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$posted_data = is_array( $posted_data ) ? $posted_data : array();
		$ticked      = array();
		$pow         = array();
		$hp          = '';

		foreach ( array_keys( self::active_checkboxes() ) as $number ) {
			$target            = 'wc-' . $number;
			$posted            = Protection::posted( $target );
			$hp                = $posted['hp'];
			$pow[ $target ]    = array(
				'salt'  => $posted['pow_salt'],
				'nonce' => $posted['pow_nonce'],
			);
			$ticked[ $number ] = ! empty( $posted_data[ self::CLASSIC_PREFIX . $number ] );
		}

		self::relay_order( $order, $ticked, $hp, $pow );
	}

	// ------------------------------------------------------------------
	// Checkout block
	// ------------------------------------------------------------------

	/**
	 * Add the checkboxes to the Checkout block. Runs on woocommerce_init.
	 */
	public static function register_block_fields(): void {
		if ( ! self::supports_block_checkout() ) {
			return;
		}

		$location = 'contact' === self::settings()['position'] ? 'contact' : 'order';

		foreach ( self::active_checkboxes() as $number => $checkbox ) {
			try {
				woocommerce_register_additional_checkout_field(
					array(
						'id'            => self::BLOCK_PREFIX . $number,
						'label'         => $checkbox['label'],
						// Not "(optional)": a checkbox is optional by nature.
						'optionalLabel' => $checkbox['label'],
						'location'      => $location,
						'type'          => 'checkbox',
						'required'      => false,
					)
				);
			} catch ( \Throwable $e ) {
				// A WooCommerce that refuses the field shows the checkout without it.
				continue;
			}
		}
	}

	/**
	 * Let the Checkout block post the proof of work with the order.
	 * Runs on woocommerce_blocks_loaded.
	 */
	public static function register_store_api_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'checkout',
				'namespace'       => self::STORE_NAMESPACE,
				'schema_callback' => array( self::class, 'store_api_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * What tbef-wc-blocks.js sends: the solved puzzle per checkbox.
	 *
	 * @return array<string, mixed>
	 */
	public static function store_api_schema(): array {
		return array(
			'hp'  => array(
				'description' => 'Honeypot, always empty from a browser.',
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
			),
			'pow' => array(
				'description' => 'Proof of work per checkbox.',
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'target' => array( 'type' => 'string' ),
						'salt'   => array( 'type' => 'string' ),
						'nonce'  => array( 'type' => 'string' ),
					),
				),
			),
		);
	}

	/**
	 * Load tbef-wc-blocks.js on a checkout page built with the Checkout block.
	 */
	public static function enqueue_block_script(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) ) {
			return;
		}

		$checkboxes = self::active_checkboxes();
		if ( array() === $checkboxes || ! self::supports_block_checkout() || ! has_block( 'woocommerce/checkout', (int) wc_get_page_id( 'checkout' ) ) ) {
			return;
		}

		Protection::enqueue();

		wp_register_script(
			self::BLOCKS_HANDLE,
			TBEF_URL . 'assets/js/tbef-wc-blocks.js',
			// The Checkout block's data stores, where WooCommerce registers them under a handle.
			array_merge( array( Protection::SCRIPT_HANDLE, 'wp-data' ), wp_script_is( 'wc-blocks-data-store', 'registered' ) ? array( 'wc-blocks-data-store' ) : array() ),
			TBEF_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script(
			self::BLOCKS_HANDLE,
			'window.tbefWooCommerce = ' . wp_json_encode(
				array(
					'namespace' => self::STORE_NAMESPACE,
					'targets'   => array_map( static fn( int $n ): string => 'wc-' . $n, array_keys( $checkboxes ) ),
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( self::BLOCKS_HANDLE );
	}

	/**
	 * Keep what the Checkout block posted until the order is processed.
	 *
	 * @param mixed $order   The order.
	 * @param mixed $request The Store API request.
	 */
	public static function block_remember( $order, $request ): void {
		if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request ) {
			return;
		}

		$extensions = $request->get_param( 'extensions' );
		$data       = is_array( $extensions ) && is_array( $extensions[ self::STORE_NAMESPACE ] ?? null ) ? $extensions[ self::STORE_NAMESPACE ] : array();

		$pow = array();
		foreach ( is_array( $data['pow'] ?? null ) ? $data['pow'] : array() as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['target'] ?? null ) || 1 !== preg_match( '/^wc-[1-9]\z/', $row['target'] ) ) {
				continue;
			}
			$pow[ $row['target'] ] = array(
				'salt'  => is_string( $row['salt'] ?? null ) ? sanitize_text_field( $row['salt'] ) : '',
				'nonce' => is_string( $row['nonce'] ?? null ) ? sanitize_text_field( $row['nonce'] ) : '',
			);
		}

		self::$block_posted[ $order->get_id() ] = array(
			'hp'  => is_string( $data['hp'] ?? null ) ? sanitize_text_field( $data['hp'] ) : '',
			'pow' => $pow,
		);
	}

	/**
	 * Send the ticked checkboxes of a Checkout block order.
	 *
	 * @param mixed $order The order.
	 */
	public static function block_order_processed( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$posted = self::$block_posted[ $order->get_id() ] ?? array(
			'hp'  => '',
			'pow' => array(),
		);
		unset( self::$block_posted[ $order->get_id() ] );

		$ticked = array();
		foreach ( array_keys( self::active_checkboxes() ) as $number ) {
			$ticked[ $number ] = self::block_field_ticked( $order, self::BLOCK_PREFIX . $number );
		}

		self::relay_order( $order, $ticked, $posted['hp'], $posted['pow'] );
	}

	/**
	 * Whether a Checkout block checkbox was ticked on an order.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $id    The field id.
	 */
	private static function block_field_ticked( \WC_Order $order, string $id ): bool {
		$value = null;

		try {
			if ( class_exists( '\Automattic\WooCommerce\Blocks\Package' ) && class_exists( '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields' ) ) {
				$service = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
				$value   = $service->get_field_from_object( $id, $order, 'other' );
			}
		} catch ( \Throwable $e ) {
			$value = null;
		}

		if ( null === $value || '' === $value ) {
			// Where WooCommerce keeps contact and order fields on the order.
			$value = $order->get_meta( '_wc_other/' . $id );
		}

		return in_array( $value, array( true, 1, '1', 'true', 'yes', 'on' ), true );
	}

	// ------------------------------------------------------------------
	// Both
	// ------------------------------------------------------------------

	/**
	 * Send an order's ticked checkboxes to theblue.email, once per order and
	 * once per theblue.email form, and note each outcome on the order.
	 *
	 * @param \WC_Order                                         $order  The order.
	 * @param array<int, bool>                                  $ticked Whether each checkbox was ticked, by number.
	 * @param string                                            $hp     The honeypot.
	 * @param array<string, array{salt: string, nonce: string}> $pow    The proof of work by target.
	 */
	private static function relay_order( \WC_Order $order, array $ticked, string $hp, array $pow ): void {
		// A failed payment sends the customer back to the same order: send once.
		if ( '' !== (string) $order->get_meta( self::META_DONE ) ) {
			return;
		}

		$checkboxes = self::active_checkboxes();
		$email      = trim( (string) $order->get_billing_email() );
		$first_name = (string) $order->get_billing_first_name();
		/* translators: %s: order number. */
		$label = sprintf( __( 'Order #%s', 'theblue-email-forms' ), $order->get_order_number() );
		$sent  = array();
		$any   = false;

		foreach ( $checkboxes as $number => $checkbox ) {
			if ( empty( $ticked[ $number ] ) ) {
				continue;
			}

			$any = true;

			// Two boxes for the same form send one signup.
			if ( isset( $sent[ $checkbox['form'] ] ) ) {
				continue;
			}
			$sent[ $checkbox['form'] ] = true;

			$target = 'wc-' . $number;
			$result = Plugin::instance()->relay()->submit(
				'woocommerce',
				$label,
				$checkbox['form'],
				array(
					'email'      => $email,
					'first_name' => $first_name,
					'consent'    => true,
					'hp'         => $hp,
					'pow_salt'   => (string) ( $pow[ $target ]['salt'] ?? '' ),
					'pow_nonce'  => (string) ( $pow[ $target ]['nonce'] ?? '' ),
					'page_url'   => function_exists( 'wc_get_checkout_url' ) ? (string) wc_get_checkout_url() : '',
				)
			);

			if ( $result->is_subscribed() ) {
				$order->add_order_note(
					/* translators: %s: the checkbox text. */
					sprintf( __( 'Newsletter: the customer ticked "%s". Sent to theblue.email; the confirmation email is on its way.', 'theblue-email-forms' ), $checkbox['label'] )
				);
				continue;
			}

			if ( null !== $result->challenge && 0 === strpos( (string) ( $result->challenge['url'] ?? '' ), TBEF_PLATFORM_URL . '/' ) ) {
				$order->update_meta_data( self::META_CHALLENGE, array_map( 'strval', $result->challenge ) + array( 'message' => $result->message ) );
			}

			$order->add_order_note(
				/* translators: 1: the checkbox text, 2: reason code, 3: message from theblue.email. */
				sprintf( __( 'Newsletter: the customer ticked "%1$s", but it was not sent to theblue.email (%2$s). %3$s', 'theblue-email-forms' ), $checkbox['label'], $result->code, $result->message )
			);
		}

		if ( $any ) {
			$order->update_meta_data( self::META_DONE, (string) time() );
			$order->save();
		}
	}

	/**
	 * When a theblue.email form is under attack, it asks the customer to finish
	 * on its own page: the thank-you page carries the button that opens it.
	 *
	 * @param mixed $order_id The order id.
	 */
	public static function thankyou_challenge( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$c = $order->get_meta( self::META_CHALLENGE );
		if ( ! is_array( $c ) || 0 !== strpos( (string) ( $c['url'] ?? '' ), TBEF_PLATFORM_URL . '/' ) ) {
			return;
		}

		$order->delete_meta_data( self::META_CHALLENGE );
		$order->save();

		printf(
			'<div class="tbef-challenge woocommerce-info"><p>%1$s</p><form method="post" action="%2$s" target="_blank" rel="noopener"><input type="hidden" name="t" value="%3$s"><button type="submit" class="button tbef-challenge__button">%4$s</button></form><p>%5$s</p></div>',
			esc_html( (string) ( $c['message'] ?? '' ) ),
			esc_url( (string) $c['url'] ),
			esc_attr( (string) ( $c['token'] ?? '' ) ),
			esc_html( (string) ( $c['button'] ?? __( 'Continue', 'theblue-email-forms' ) ) ),
			esc_html( (string) ( $c['note'] ?? '' ) )
		);
	}
}
