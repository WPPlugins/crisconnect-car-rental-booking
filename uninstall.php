<?php
/**
 * Runs when the plugin is deleted from the admin.
 *
 * Data removal is opt-in: tables and posts are only dropped when the
 * site owner enabled "remove data on uninstall" in DriveBook settings.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Roles and capabilities are configuration, not data: always removed.
// Users keep their role slug, so a reinstall restores their access.
foreach ( [ 'drivebook_manager', 'drivebook_desk', 'drivebook_workshop', 'drivebook_driver' ] as $drivebook_role ) {
	remove_role( $drivebook_role );
}

$drivebook_admin = get_role( 'administrator' );

if ( $drivebook_admin ) {
	foreach ( [ 'drivebook_access', 'drivebook_bookings', 'drivebook_deliveries', 'drivebook_fleet', 'drivebook_maintenance', 'drivebook_finance', 'drivebook_settings', 'drivebook_team' ] as $drivebook_cap ) {
		$drivebook_admin->remove_cap( $drivebook_cap );
	}
}

delete_option( 'drivebook_caps_version' );

if ( ! get_option( 'drivebook_remove_data_on_uninstall' ) ) {
	return;
}

global $wpdb;

$drivebook_prefix = $wpdb->prefix . 'drivebook_';

foreach ( [ 'contracts', 'drivers', 'vehicle_costs', 'locations', 'extras', 'taxes', 'restrictions', 'seasons', 'price_types', 'discounts', 'customers', 'maintenance', 'documents', 'damages', 'partners', 'invoices', 'coupons' ] as $drivebook_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $drivebook_prefix . $drivebook_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

$drivebook_dirs = array_filter(
	[
		(string) get_option( 'drivebook_private_dir', '' ),
		wp_upload_dir( null, false )['basedir'] . '/drivebook-private',
	]
);

foreach ( array_unique( $drivebook_dirs ) as $drivebook_private ) {
	if ( ! is_dir( $drivebook_private ) ) {
		continue;
	}
	foreach ( (array) glob( $drivebook_private . '/{,.}*', GLOB_BRACE ) as $drivebook_file ) {
		if ( is_file( $drivebook_file ) ) {
			wp_delete_file( $drivebook_file );
		}
	}
	rmdir( $drivebook_private ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}

delete_option( 'drivebook_private_dir' );

foreach ( [ 'drivebook_vehicle', 'drivebook_booking' ] as $drivebook_post_type ) {
	$drivebook_ids = get_posts(
		[
			'post_type'      => $drivebook_post_type,
			'post_status'    => 'any',
			'numberposts'    => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		]
	);

	foreach ( $drivebook_ids as $drivebook_id ) {
		wp_delete_post( $drivebook_id, true );
	}
}

// Every drivebook_* option, including invoicing credentials and tokens.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'drivebook_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_clear_scheduled_hook( 'drivebook_invoicing_keepalive' );
wp_clear_scheduled_hook( 'drivebook_reminders' );
