<?php
/**
 * Removes everything the plugin stored. Contact Form 7 forms keep their
 * theblue.email tab settings (a form property, stored with the form), and
 * Gravity Forms keeps its feeds until the add-on is uninstalled from Forms,
 * Settings, Uninstall, as with every add-on. WooCommerce orders keep the
 * newsletter choice and the notes made on them, as part of the order record.
 *
 * @package TheBlueEmail\Forms
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'tbef_api_key', 'tbef_account', 'tbef_state', 'tbef_forms', 'tbef_unallowed_forms', 'tbef_activity', 'tbef_admin_bar', 'tbef_woocommerce_settings' ) as $tbef_option ) {
	delete_option( $tbef_option );
}
