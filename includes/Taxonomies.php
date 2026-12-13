<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * Vehicle taxonomies: hierarchical categories (Economy, SUV, Van…)
 * and flat features (A/C, GPS, Bluetooth…).
 */
final class Taxonomies {

	public const CATEGORY = 'drivebook_vehicle_cat';
	public const FEATURE  = 'drivebook_feature';

	public static function register(): void {
		register_taxonomy(
			self::CATEGORY,
			PostTypes\Vehicle::POST_TYPE,
			[
				'labels'       => [
					'name'          => __( 'Vehicle Categories', 'crisconnect-car-rental-booking' ),
					'singular_name' => __( 'Vehicle Category', 'crisconnect-car-rental-booking' ),
					'add_new_item'  => __( 'Add New Category', 'crisconnect-car-rental-booking' ),
				],
				'hierarchical' => true,
				'public'       => true,
				'rewrite'      => [ 'slug' => 'vehicle-category' ],
				'show_in_rest' => true,
			]
		);

		register_taxonomy(
			self::FEATURE,
			PostTypes\Vehicle::POST_TYPE,
			[
				'labels'       => [
					'name'          => __( 'Features', 'crisconnect-car-rental-booking' ),
					'singular_name' => __( 'Feature', 'crisconnect-car-rental-booking' ),
					'add_new_item'  => __( 'Add New Feature', 'crisconnect-car-rental-booking' ),
				],
				'hierarchical' => false,
				'public'       => true,
				'rewrite'      => [ 'slug' => 'vehicle-feature' ],
				'show_in_rest' => true,
			]
		);
	}
}
