<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin activation.
 */
final class Activator {

	public static function activate(): void {
		Database\Schema::create_tables();
		Capabilities::install();

		PostTypes\Vehicle::register();
		PostTypes\Booking::register();
		Taxonomies::register();
		flush_rewrite_rules();
	}
}
