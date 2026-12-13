<?php
declare( strict_types=1 );

namespace DriveBook\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * "Vehicle" custom post type — the public fleet catalogue.
 */
final class Vehicle {

	public const POST_TYPE = 'drivebook_vehicle';

	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'       => [
					'name'          => __( 'Vehicles', 'crisconnect-car-rental-booking' ),
					'singular_name' => __( 'Vehicle', 'crisconnect-car-rental-booking' ),
					'add_new_item'  => __( 'Add New Vehicle', 'crisconnect-car-rental-booking' ),
					'edit_item'     => __( 'Edit Vehicle', 'crisconnect-car-rental-booking' ),
					'search_items'  => __( 'Search Vehicles', 'crisconnect-car-rental-booking' ),
				],
				'public'       => true,
				'has_archive'  => true,
				'rewrite'      => [ 'slug' => 'vehicles' ],
				'show_ui'      => false, // Managed entirely from the DriveBook admin app.
				'show_in_rest' => true,
				'supports'     => [ 'title', 'editor', 'thumbnail', 'excerpt' ],
			]
		);
	}
}
