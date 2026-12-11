<?php
/**
 * The theblue.email page, a top-level item in the admin menu.
 *
 * @package TheBlueEmail\Forms
 */

declare(strict_types=1);

namespace TheBlueEmail\Forms;

use TheBlueEmail\Forms\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Connect and disconnect, the account's forms with their shortcodes and an
 * "Allow this site" button, which integrations are active, and the recent
 * signups they relayed, and whether the toolbar shows a link here. Every action is an admin-post form with a nonce and
 * the manage_options capability.
 */
class Settings_Page {

	public const SLUG = 'theblue-email-forms';

	/**
	 * The page's screen ID.
	 */
	public const SCREEN = 'toplevel_page_' . self::SLUG;

	private const ACTIONS = array( 'connect', 'disconnect', 'refresh', 'allow', 'clear_log', 'display', 'woocommerce' );

	/**
	 * Constructor.
	 *
	 * @param Connection   $connection The connection.
	 * @param Client       $client     The platform client.
	 * @param Forms        $forms      The cached forms.
	 * @param Embed        $embed      The embed printer.
	 * @param Activity_Log $log        The activity log.
	 */
	public function __construct(
		private Connection $connection,
		private Client $client,
		private Forms $forms,
		private Embed $embed,
		private Activity_Log $log
	) {}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'redirect_old_url' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TBEF_FILE ), array( $this, 'action_links' ) );

		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_tbef_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * The page, a top-level menu item with the site's icon. 'none' leaves the
	 * icon box empty for Admin_Bar::styles() to paint in the icon's own blue.
	 */
	public function menu(): void {
		$hook = add_menu_page(
			__( 'theblue.email', 'theblue-email-forms' ),
			__( 'theblue.email', 'theblue-email-forms' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			'none'
		);

		if ( $hook ) {
			add_action( 'admin_print_styles-' . $hook, array( $this, 'assets' ) );
		}
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param array<int|string, string> $links The links.
	 * @return array<int|string, string>
	 */
	public function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'theblue-email-forms' ) . '</a>' );

		return $links;
	}

	/**
	 * The page's URL.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * The page lived under Settings in 1.0.0: send bookmarks there to its new place.
	 */
	public function redirect_old_url(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only redirect, compared to a constant.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'options-general.php' === $pagenow && self::SLUG === $page && current_user_can( 'manage_options' ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/**
	 * Styles and the copy button.
	 */
	public function assets(): void {
		wp_enqueue_style( 'tbef-settings', TBEF_URL . 'assets/admin/settings.css', array(), TBEF_VERSION );
		wp_enqueue_script( 'tbef-settings', TBEF_URL . 'assets/admin/settings.js', array(), TBEF_VERSION, array( 'in_footer' => true ) );
	}

	// ------------------------------------------------------------------
	// Actions
	// ------------------------------------------------------------------

	/**
	 * Connect with a pasted key.
	 */
	public function handle_connect(): void {
		$this->guard( 'connect' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above checks the nonce and the capability.
		$key = isset( $_POST['tbef_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['tbef_key'] ) ) ) : '';

		if ( ! Connection::is_valid_key_format( $key ) ) {
			$this->back( 'error', __( 'That does not look like a theblue.email key. It starts with tbe_ followed by 32 letters and digits.', 'theblue-email-forms' ) );
		}

		$response = $this->client->account_for_key( $key );

		if ( ! $response->ok() ) {
			$this->back( 'error', $response->message );
		}

		if ( ! $this->connection->save( $key, $response->data ) ) {
			$this->back( 'error', __( 'This server cannot encrypt the key (it needs the sodium or OpenSSL PHP extension).', 'theblue-email-forms' ) );
		}

		$forms = $this->forms->refresh();
		$this->back(
			'success',
			$forms->ok()
				? __( 'Connected. Your forms are listed below.', 'theblue-email-forms' )
				: __( 'Connected, but the forms could not be loaded yet. Use Refresh forms.', 'theblue-email-forms' )
		);
	}

	/**
	 * Forget the key.
	 */
	public function handle_disconnect(): void {
		$this->guard( 'disconnect' );
		$this->connection->forget();
		$this->forms->clear();
		$this->back( 'success', __( 'Disconnected. Forms already placed on pages keep working; revoke the key in theblue.email if you no longer need it.', 'theblue-email-forms' ) );
	}

	/**
	 * Load the forms again.
	 */
	public function handle_refresh(): void {
		$this->guard( 'refresh' );
		$response = $this->forms->refresh();
		$this->back( $response->ok() ? 'success' : 'error', $response->ok() ? __( 'Forms refreshed.', 'theblue-email-forms' ) : $response->message );
	}

	/**
	 * Allow this site on one form.
	 */
	public function handle_allow(): void {
		$this->guard( 'allow' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above checks the nonce and the capability.
		$key    = isset( $_POST['tbef_form'] ) ? sanitize_key( wp_unslash( $_POST['tbef_form'] ) ) : '';
		$result = 1 === preg_match( '/^[a-f0-9]{12}\z/', $key )
			? Rest::allow( $key, $this->client, $this->forms, $this->embed )
			: array(
				'ok'      => false,
				'message' => __( 'Form not found.', 'theblue-email-forms' ),
			);
		$this->back( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	/**
	 * Empty the activity log.
	 */
	public function handle_clear_log(): void {
		$this->guard( 'clear_log' );
		$this->log->clear();
		$this->back( 'success', __( 'Activity cleared.', 'theblue-email-forms' ) );
	}

	/**
	 * Show or hide the toolbar link.
	 */
	public function handle_display(): void {
		$this->guard( 'display' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() above checks the nonce and the capability.
		$shown = isset( $_POST['tbef_admin_bar'] ) && is_string( $_POST['tbef_admin_bar'] ) ? sanitize_key( wp_unslash( $_POST['tbef_admin_bar'] ) ) : '';
		Admin_Bar::set_enabled( '1' === $shown );
		$this->back( 'success', __( 'Display settings saved.', 'theblue-email-forms' ) );
	}

	/**
	 * Save the WooCommerce checkout checkboxes.
	 */
	public function handle_woocommerce(): void {
		$this->guard( 'woocommerce' );
		WooCommerce::save_from_post();
		$this->back(
			'success',
			class_exists( 'WooCommerce' )
				? __( 'Checkout checkboxes saved.', 'theblue-email-forms' )
				: __( 'Checkout checkboxes saved. They show once WooCommerce is active.', 'theblue-email-forms' )
		);
	}

	/**
	 * Capability and nonce for an action.
	 *
	 * @param string $action The action.
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'theblue-email-forms' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'tbef_' . $action );
	}

	/**
	 * Back to the page with a message.
	 *
	 * @param string $type    success or error.
	 * @param string $message The message.
	 * @return never
	 */
	private function back( string $type, string $message ): never {
		set_transient(
			'tbef_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url() );
		exit;
	}

	// ------------------------------------------------------------------
	// Page
	// ------------------------------------------------------------------

	/**
	 * The page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( $this->connection->is_connected() && ! $this->connection->is_revoked() ) {
			$this->forms->refresh_if_stale();
		}

		// Notices from WordPress and other plugins land at .wp-header-end, above the stage.
		echo '<div class="wrap tbef-settings"><hr class="wp-header-end">';

		$this->flash();

		if ( $this->connection->is_connected() ) {
			$this->connected_card();
			echo '<div class="tbef-paper">';
			$this->forms_card();
			$this->integrations_card();
			$this->woocommerce_card();
			$this->activity_card();
			$this->display_card();
			echo '</div>';
		} else {
			$this->connect_card();
			echo '<div class="tbef-paper">';
			$this->display_card();
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * The page title: the theblue.email wordmark, set on the stage.
	 */
	private function brand(): void {
		printf(
			'<h1 class="tbef-stage__brand"><img src="%1$s" alt="%2$s" width="127" height="22"></h1>',
			esc_url( TBEF_URL . 'assets/images/wordmark-on-stage.svg' ),
			esc_attr__( 'theblue.email', 'theblue-email-forms' )
		);
	}

	/**
	 * The message an action left.
	 */
	private function flash(): void {
		$key    = 'tbef_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );

		if ( is_array( $notice ) && isset( $notice['message'] ) ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				'success' === ( $notice['type'] ?? '' ) ? 'success' : 'error',
				esc_html( (string) $notice['message'] )
			);
		}
	}

	/**
	 * The opening tag and hidden fields of an action form.
	 *
	 * @param string $action The action.
	 */
	private function form_open( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tbef-inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'tbef_' . $action ) . '">';
		wp_nonce_field( 'tbef_' . $action );
	}

	/**
	 * Not connected yet.
	 */
	private function connect_card(): void {
		echo '<section class="tbef-stage tbef-stage--connect"><div class="tbef-stage__top">';
		$this->brand();
		echo '</div>';

		if ( $this->connection->is_unreadable() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The stored key can no longer be read, usually because the site\'s security keys changed. Paste the key again.', 'theblue-email-forms' ) . '</p></div>';
		}

		echo '<div class="tbef-connect"><h2 class="tbef-connect__title">' . esc_html__( 'Connect your theblue.email account', 'theblue-email-forms' ) . '</h2>';
		echo '<div class="tbef-connect__body"><ol class="tbef-steps">';
		echo '<li>' . wp_kses_post(
			sprintf(
				/* translators: %s: link to theblue.email. */
				__( 'In %s, open Integrations and generate a <strong>Website key</strong>. It works on every plan.', 'theblue-email-forms' ),
				'<a href="' . esc_url( TBEF_PLATFORM_URL . '/app/integrations' ) . '" target="_blank" rel="noopener">theblue.email</a>'
			)
		) . '</li>';
		echo '<li>' . esc_html__( 'Paste it here and connect.', 'theblue-email-forms' );

		$this->form_open( 'connect' );
		echo '<label for="tbef_key" class="screen-reader-text">' . esc_html__( 'Website key', 'theblue-email-forms' ) . '</label>';
		echo '<span class="tbef-keyfield"><input type="password" id="tbef_key" name="tbef_key" class="code" autocomplete="off" spellcheck="false" placeholder="tbe_..." required pattern="tbe_[a-f0-9]{32}"> ';
		submit_button( __( 'Connect', 'theblue-email-forms' ), 'primary', 'submit', false );
		echo '</span></form></li></ol>';

		echo '<p class="tbef-stage__note">' . esc_html__( 'The key is stored encrypted and is never shown again in full. A Website key can only read your forms, allow this site on them and pass on signups; it cannot read your subscribers or send email.', 'theblue-email-forms' ) . '</p>';
		echo '</div></div></section>';
	}

	/**
	 * The account this site is connected to, set on the stage.
	 */
	private function connected_card(): void {
		$account = $this->connection->account();
		$email   = (string) ( $account['email'] ?? '' );

		echo '<section class="tbef-stage"><div class="tbef-stage__top">';
		$this->brand();
		echo '<div class="tbef-stage__actions">';
		$this->form_open( 'refresh' );
		submit_button( __( 'Refresh forms', 'theblue-email-forms' ), 'secondary', 'submit', false );
		echo '</form> ';
		$this->form_open( 'disconnect' );
		submit_button( __( 'Disconnect', 'theblue-email-forms' ), 'delete', 'submit', false );
		echo '</form></div></div>';

		if ( $this->connection->is_revoked() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'theblue.email no longer accepts this key. It may have been revoked. Disconnect and connect again with a new Website key.', 'theblue-email-forms' ) . '</p></div>';
		}

		echo '<dl class="tbef-facts">';
		echo '<div class="tbef-facts__item"><dt>' . esc_html__( 'Account', 'theblue-email-forms' ) . '</dt><dd>' . esc_html( (string) ( $account['name'] ?? '' ) );
		if ( '' !== $email ) {
			echo '<span class="tbef-facts__sub">' . esc_html( $email ) . '</span>';
		}
		echo '</dd></div>';
		echo '<div class="tbef-facts__item"><dt>' . esc_html__( 'Plan', 'theblue-email-forms' ) . '</dt><dd>' . esc_html( ucfirst( (string) ( $account['plan'] ?? '' ) ) ) . '</dd></div>';
		echo '<div class="tbef-facts__item"><dt>' . esc_html__( 'Key', 'theblue-email-forms' ) . '</dt><dd><code>' . esc_html( $this->connection->key_prefix() ) . '…</code></dd></div>';
		echo '<div class="tbef-facts__item"><dt>' . esc_html__( 'This site', 'theblue-email-forms' ) . '</dt><dd><code>' . esc_html( Forms::site_host() ) . '</code></dd></div>';
		echo '</dl></section>';
	}

	/**
	 * The account's forms.
	 */
	private function forms_card(): void {
		$forms = $this->forms->all();

		echo '<section class="tbef-section"><h2 class="tbef-section__title">' . esc_html__( 'Your forms', 'theblue-email-forms' ) . '</h2>';
		echo '<p class="tbef-section__lead">' . esc_html__( 'Add the "theblue.email form" block to a page, or paste a shortcode. A form shows only on sites on its allowed domains.', 'theblue-email-forms' ) . '</p>';

		if ( array() === $forms ) {
			echo '<p class="tbef-empty">' . esc_html__( 'No forms yet. Create one under Forms in theblue.email, then refresh.', 'theblue-email-forms' ) . '</p></section>';
			return;
		}

		echo '<div class="tbef-scroll"><table class="tbef-table tbef-forms"><thead><tr>';
		echo '<th>' . esc_html__( 'Form', 'theblue-email-forms' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'theblue-email-forms' ) . '</th>';
		echo '<th>' . esc_html__( 'List', 'theblue-email-forms' ) . '</th>';
		echo '<th>' . esc_html__( 'This site', 'theblue-email-forms' ) . '</th>';
		echo '<th>' . esc_html__( 'Shortcode', 'theblue-email-forms' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $forms as $form ) {
			$key       = (string) $form['public_key'];
			$shortcode = Shortcode::for_key( $key );

			echo '<tr><td><strong>' . esc_html( (string) $form['name'] ) . '</strong></td>';
			echo '<td>' . ( 'active' === $form['status'] ? '<span class="tbef-pill tbef-pill--live">' . esc_html__( 'Live', 'theblue-email-forms' ) . '</span>' : '<span class="tbef-pill">' . esc_html__( 'Draft', 'theblue-email-forms' ) . '</span>' ) . '</td>';
			echo '<td>' . esc_html( '' !== $form['list'] ? (string) $form['list'] : '-' ) . '</td><td>';

			if ( Forms::allows_this_site( $form ) ) {
				echo '<span class="tbef-pill tbef-pill--ok">' . esc_html__( 'Allowed', 'theblue-email-forms' ) . '</span>';
			} else {
				$this->form_open( 'allow' );
				echo '<input type="hidden" name="tbef_form" value="' . esc_attr( $key ) . '">';
				submit_button( __( 'Allow this site', 'theblue-email-forms' ), 'secondary small', 'submit', false );
				echo '</form>';
			}

			echo '</td><td><code class="tbef-code">' . esc_html( $shortcode ) . '</code> <button type="button" class="button button-small tbef-copy" data-copy="' . esc_attr( $shortcode ) . '">' . esc_html__( 'Copy', 'theblue-email-forms' ) . '</button></td></tr>';
		}

		echo '</tbody></table></div>';

		$fetched = $this->forms->fetched_at();
		if ( $fetched > 0 ) {
			/* translators: %s: how long ago, e.g. 5 mins. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Loaded %s ago.', 'theblue-email-forms' ), human_time_diff( $fetched ) ) ) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * Gravity Forms, Contact Form 7 and WooCommerce.
	 */
	private function integrations_card(): void {
		echo '<section class="tbef-section"><h2 class="tbef-section__title">' . esc_html__( 'Signups from other form plugins', 'theblue-email-forms' ) . '</h2>';
		echo '<p class="tbef-section__lead">' . esc_html__( 'Send the people who fill in a contact, order or registration form to a theblue.email form. Each signup gets the same protection as a theblue.email form: a hidden honeypot field, an invisible proof-of-work check in the visitor\'s browser, rate limits, and double opt-in, so nobody joins a list without confirming.', 'theblue-email-forms' ) . '</p><ul class="tbef-integrations">';

		$rows = array(
			array(
				'Gravity Forms',
				class_exists( 'GFForms' ),
				__( 'Open a form, then Settings, theblue.email, and add a feed. Use a consent checkbox as the feed condition.', 'theblue-email-forms' ),
			),
			array(
				'Contact Form 7',
				defined( 'WPCF7_VERSION' ),
				__( 'Edit a contact form and open the theblue.email tab. Add an [acceptance newsletter optional] field and name it as the consent field.', 'theblue-email-forms' ),
			),
			array(
				'WooCommerce',
				class_exists( 'WooCommerce' ),
				__( 'Add newsletter checkboxes to the checkout under "WooCommerce checkout" below.', 'theblue-email-forms' ),
			),
		);

		foreach ( $rows as $row ) {
			echo '<li class="tbef-integration"><strong class="tbef-integration__name">' . esc_html( $row[0] ) . '</strong> ';
			echo $row[1]
				? '<span class="tbef-pill tbef-pill--ok">' . esc_html__( 'active', 'theblue-email-forms' ) . '</span><span class="tbef-integration__how">' . esc_html( $row[2] ) . '</span>'
				: '<span class="tbef-pill">' . esc_html__( 'not installed', 'theblue-email-forms' ) . '</span>';
			echo '</li>';
		}

		echo '</ul></section>';
	}

	/**
	 * The newsletter checkboxes on the WooCommerce checkout.
	 */
	private function woocommerce_card(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$settings = WooCommerce::settings();
		$forms    = $this->forms->all();

		echo '<section class="tbef-section" id="tbef-woocommerce"><h2 class="tbef-section__title">' . esc_html__( 'WooCommerce checkout', 'theblue-email-forms' ) . '</h2>';
		echo '<p class="tbef-section__lead">' . esc_html__( 'Add up to five newsletter checkboxes to the checkout, each with its own text and its own theblue.email form. When a customer ticks one and places the order, their billing email and first name are sent to that form, and they join its list once they confirm. Boxes are never ticked in advance. The outcome is added to the order as a note.', 'theblue-email-forms' ) . '</p>';

		if ( array() === $forms ) {
			echo '<p class="tbef-empty">' . esc_html__( 'No forms yet. Create one under Forms in theblue.email, then refresh.', 'theblue-email-forms' ) . '</p></section>';
			return;
		}

		$this->form_open( 'woocommerce' );
		echo '<div class="tbef-scroll"><table class="tbef-table tbef-wc"><thead><tr>';
		echo '<th>' . esc_html__( 'Checkbox', 'theblue-email-forms' ) . '</th>';
		echo '<th>' . esc_html__( 'theblue.email form', 'theblue-email-forms' ) . '</th>';
		echo '<th>' . esc_html__( 'Text next to the checkbox', 'theblue-email-forms' ) . '</th>';
		echo '</tr></thead><tbody>';

		// The saved checkboxes and one empty row to add another, up to the limit.
		$rows = $settings['checkboxes'];
		if ( count( $rows ) < WooCommerce::MAX ) {
			$rows[] = array(
				'form'  => '',
				'label' => '',
			);
		}

		foreach ( $rows as $i => $row ) {
			$id = 'tbef-wc-' . $i;
			echo '<tr><td>' . esc_html( (string) ( $i + 1 ) ) . '</td>';
			echo '<td><label for="' . esc_attr( $id . '-form' ) . '" class="screen-reader-text">' . esc_html__( 'theblue.email form', 'theblue-email-forms' ) . '</label>';
			echo '<select id="' . esc_attr( $id . '-form' ) . '" name="tbef_wc[checkboxes][' . esc_attr( (string) $i ) . '][form]">';
			echo '<option value="">' . esc_html( '' === $row['form'] ? __( 'Add a checkbox: choose a form', 'theblue-email-forms' ) : __( 'None (remove this checkbox)', 'theblue-email-forms' ) ) . '</option>';
			foreach ( $forms as $form ) {
				$label = (string) $form['name'];
				if ( 'active' !== $form['status'] ) {
					/* translators: %s: form name. */
					$label = sprintf( __( '%s (draft)', 'theblue-email-forms' ), $label );
				}
				echo '<option value="' . esc_attr( (string) $form['public_key'] ) . '" ' . selected( $row['form'], $form['public_key'], false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td>';
			echo '<td><label for="' . esc_attr( $id . '-label' ) . '" class="screen-reader-text">' . esc_html__( 'Text next to the checkbox', 'theblue-email-forms' ) . '</label>';
			echo '<input type="text" class="regular-text" id="' . esc_attr( $id . '-label' ) . '" name="tbef_wc[checkboxes][' . esc_attr( (string) $i ) . '][label]" value="' . esc_attr( $row['label'] ) . '" placeholder="' . esc_attr( WooCommerce::default_label() ) . '" maxlength="250"></td></tr>';
		}

		echo '</tbody></table></div>';

		echo '<p class="tbef-field"><label for="tbef-wc-position">' . esc_html__( 'Where the checkboxes go', 'theblue-email-forms' ) . '</label> <select id="tbef-wc-position" name="tbef_wc[position]">';
		foreach ( WooCommerce::positions() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $settings['position'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="description">' . esc_html__( 'Leave the text empty to use "Send me the newsletter". On the Checkout block, a checkbox below the email address is remembered for customers with an account, so it may already be ticked on their next order; below the order notes it is asked afresh every time.', 'theblue-email-forms' ) . '</p>';

		if ( ! WooCommerce::supports_block_checkout() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This version of WooCommerce can add the checkboxes only to the classic checkout. Update to WooCommerce 8.9 or later to show them on the Checkout block too.', 'theblue-email-forms' ) . '</p></div>';
		}

		echo '<div class="tbef-section__foot">';
		submit_button( __( 'Save checkboxes', 'theblue-email-forms' ), 'secondary small', 'submit', false );
		echo '</div></form></section>';
	}

	/**
	 * The last relayed signups.
	 */
	private function activity_card(): void {
		$entries = array_reverse( $this->log->all() );

		echo '<section class="tbef-section"><h2 class="tbef-section__title">' . esc_html__( 'Recent signups from other form plugins', 'theblue-email-forms' ) . '</h2>';

		if ( array() === $entries ) {
			echo '<p class="tbef-empty">' . esc_html__( 'Nothing yet.', 'theblue-email-forms' ) . '</p></section>';
			return;
		}

		echo '<div class="tbef-scroll"><table class="tbef-table"><thead><tr>';
		foreach ( array( __( 'When', 'theblue-email-forms' ), __( 'Form', 'theblue-email-forms' ), __( 'Address', 'theblue-email-forms' ), __( 'Result', 'theblue-email-forms' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $entries as $e ) {
			$source = match ( (string) ( $e['source'] ?? '' ) ) {
				'gravityforms' => 'Gravity Forms',
				'woocommerce'  => 'WooCommerce',
				default        => 'Contact Form 7',
			};
			echo '<tr><td>' . esc_html( wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) $e['time'] ) ) . '</td>';
			echo '<td>' . esc_html( $source . ': ' . (string) ( $e['label'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $e['email'] ?? '' ) ) . '</td>';
			echo '<td class="tbef-result tbef-result--' . esc_attr( sanitize_html_class( (string) ( $e['outcome'] ?? '' ) ) ) . '">' . esc_html( self::describe( (string) ( $e['outcome'] ?? '' ), (string) ( $e['detail'] ?? '' ) ) ) . '</td></tr>';
		}

		echo '</tbody></table></div><div class="tbef-section__foot">';
		$this->form_open( 'clear_log' );
		submit_button( __( 'Clear', 'theblue-email-forms' ), 'secondary small', 'submit', false );
		echo '</form></div></section>';
	}

	/**
	 * Where the plugin shows itself in the admin.
	 */
	private function display_card(): void {
		echo '<section class="tbef-section"><h2 class="tbef-section__title">' . esc_html__( 'Display', 'theblue-email-forms' ) . '</h2>';
		$this->form_open( 'display' );
		echo '<p class="tbef-check"><label><input type="checkbox" name="tbef_admin_bar" value="1"' . checked( Admin_Bar::is_enabled(), true, false ) . '> ';
		echo esc_html__( 'Show a theblue.email link in the toolbar at the top of the screen', 'theblue-email-forms' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Only people who can manage this site see it.', 'theblue-email-forms' ) . '</p>';
		echo '<div class="tbef-section__foot">';
		submit_button( __( 'Save', 'theblue-email-forms' ), 'secondary small', 'submit', false );
		echo '</div></form></section>';
	}

	/**
	 * A result in words.
	 *
	 * @param string $outcome subscribed, refused or skipped.
	 * @param string $code    The reason code.
	 */
	public static function describe( string $outcome, string $code ): string {
		if ( 'subscribed' === $outcome ) {
			return __( 'Sent, confirmation email on its way', 'theblue-email-forms' );
		}

		$reasons = array(
			'tbef_honeypot'          => __( 'Refused: the hidden field was filled in (a bot)', 'theblue-email-forms' ),
			'tbe_honeypot'           => __( 'Refused: the hidden field was filled in (a bot)', 'theblue-email-forms' ),
			'tbef_invalid_email'     => __( 'Refused: not a valid address', 'theblue-email-forms' ),
			'tbe_invalid_email'      => __( 'Refused: not a valid address', 'theblue-email-forms' ),
			'tbef_rate_limited'      => __( 'Refused: too many signups from one visitor', 'theblue-email-forms' ),
			'tbe_rate_limited'       => __( 'Refused: too many attempts', 'theblue-email-forms' ),
			'tbe_pow_required'       => __( 'Refused: the browser check was missing or out of date (JavaScript off, or the page was open for over an hour)', 'theblue-email-forms' ),
			'tbe_challenge_required' => __( 'Waiting: the form is under attack, so the visitor was asked to finish a check on theblue.email', 'theblue-email-forms' ),
			'tbe_form_not_found'     => __( 'Refused: the theblue.email form is a draft or was deleted', 'theblue-email-forms' ),
			'tbe_auth_invalid'       => __( 'Refused: the key was revoked', 'theblue-email-forms' ),
			'tbe_auth_suspended'     => __( 'Refused: the theblue.email subscription has ended', 'theblue-email-forms' ),
			'tbef_unreachable'       => __( 'Failed: theblue.email could not be reached', 'theblue-email-forms' ),
			'tbef_not_connected'     => __( 'Failed: this site is not connected', 'theblue-email-forms' ),
			'tbef_no_target'         => __( 'Failed: no theblue.email form is chosen', 'theblue-email-forms' ),
		);

		/* translators: %s: reason code. */
		return $reasons[ $code ] ?? sprintf( __( 'Refused (%s)', 'theblue-email-forms' ), $code );
	}
}
