<?php
/**
 * Plugin Name:       CrisConnect Car Rental Booking & Fleet
 * Plugin URI:        https://crisconnect.pt/loja/crisconnect-car-rental
 * Description:       Modern car rental management for WordPress — fleet, bookings without overbooking, pricing, a public booking form and customer emails.
 * Version:           0.2.45
 * Requires at least: 6.2
 * Requires PHP:      8.2
 * Author:            CrisConnect
 * Author URI:        https://crisconnect.pt
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       crisconnect-car-rental-booking
 * Domain Path:       /languages
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'DRIVEBOOK_VERSION', '0.2.45' );
define( 'DRIVEBOOK_FILE', __FILE__ );
define( 'DRIVEBOOK_PATH', plugin_dir_path( __FILE__ ) );
define( 'DRIVEBOOK_URL', plugin_dir_url( __FILE__ ) );

require_once DRIVEBOOK_PATH . 'includes/Autoloader.php';
DriveBook\Autoloader::register();

register_activation_hook( __FILE__, [ DriveBook\Activator::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ DriveBook\Deactivator::class, 'deactivate' ] );

/**
 * Returns the main plugin instance.
 */
function drivebook(): DriveBook\Plugin {
	return DriveBook\Plugin::instance();
}

// Boot after every plugin has loaded, so add-ons can register their modules first.
add_action( 'plugins_loaded', static fn() => drivebook()->boot() );
