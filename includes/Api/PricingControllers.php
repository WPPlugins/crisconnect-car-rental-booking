<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Services\Discounts;
use DriveBook\Services\PriceTypes;
use DriveBook\Services\Seasons;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for the advanced pricing entities: seasons, price types
 * and duration discounts. Reads for staff, writes for admins.
 */
final class PricingControllers {

	public static function register(): void {
		self::route( 'seasons', [ self::class, 'season_sanitize' ], Seasons::class );
		self::route( 'price-types', [ self::class, 'price_type_sanitize' ], PriceTypes::class );
		self::route( 'discounts', [ self::class, 'discount_sanitize' ], Discounts::class );
	}

	/**
	 * Registers list/create/update/delete routes for one entity.
	 *
	 * @param callable                                       $sanitize Request sanitizer returning data array or WP_Error.
	 * @param class-string<Seasons|PriceTypes|Discounts> $service Service class with all/find/create/update/delete.
	 */
	private static function route( string $base, callable $sanitize, string $service ): void {
		$admin = static fn(): bool => current_user_can( \DriveBook\Capabilities::SETTINGS );

		register_rest_route(
			Routes::REST_NAMESPACE,
			"/{$base}",
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( $service::all() ),
					'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( \WP_REST_Request $request ) use ( $sanitize, $service ) {
						$data = $sanitize( $request );

						if ( is_wp_error( $data ) ) {
							return $data;
						}

						$id = Discounts::class === $service
							? $service::create( $data['min_days'], $data['percent'] )
							: $service::create( $data );

						return rest_ensure_response( $service::find( $id ) );
					},
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			"/{$base}/(?P<id>\d+)",
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( \WP_REST_Request $request ) use ( $sanitize, $service ) {
						$id = (int) $request['id'];

						if ( ! $service::find( $id ) ) {
							return new \WP_Error( 'drivebook_not_found', __( 'Item not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
						}

						$data = $sanitize( $request );

						if ( is_wp_error( $data ) ) {
							return $data;
						}

						if ( Discounts::class === $service ) {
							$service::update( $id, $data['min_days'], $data['percent'] );
						} else {
							$service::update( $id, $data );
						}

						return rest_ensure_response( $service::find( $id ) );
					},
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( \WP_REST_Request $request ) use ( $service ) {
						$id = (int) $request['id'];

						if ( ! $service::find( $id ) ) {
							return new \WP_Error( 'drivebook_not_found', __( 'Item not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
						}

						$service::delete( $id );

						return rest_ensure_response( [ 'deleted' => true ] );
					},
				],
			]
		);
	}

	public static function season_sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_name', __( 'Season name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$from  = (string) $request->get_param( 'date_from' );
		$to    = (string) $request->get_param( 'date_to' );
		$valid = static fn( string $d ): bool => (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d );

		if ( ! $valid( $from ) || ! $valid( $to ) || $to < $from ) {
			return new \WP_Error( 'drivebook_invalid_dates', __( 'Invalid season dates.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return [
			'name'       => $name,
			'date_from'  => $from,
			'date_to'    => $to,
			'adjustment'  => (float) $request->get_param( 'adjustment' ),
			// Empty = every vehicle.
			'vehicle_ids' => array_values(
				array_filter(
					array_map( 'intval', (array) ( $request->get_param( 'vehicle_ids' ) ?? [] ) ),
					static fn( int $id ): bool => \DriveBook\PostTypes\Vehicle::POST_TYPE === get_post_type( $id )
				)
			),
		];
	}

	public static function price_type_sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_name', __( 'Price type name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return [
			'name'       => $name,
			'mode'       => sanitize_key( (string) $request->get_param( 'mode' ) ),
			'amount'     => max( 0, (float) $request->get_param( 'amount' ) ),
			'is_default' => rest_sanitize_boolean( $request->get_param( 'is_default' ) ),
		];
	}

	public static function discount_sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$min_days = absint( (string) $request->get_param( 'min_days' ) );

		if ( $min_days < 1 ) {
			return new \WP_Error( 'drivebook_invalid_discount', __( 'Minimum days must be at least 1.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return [
			'min_days' => $min_days,
			'percent'  => max( 0, (float) $request->get_param( 'percent' ) ),
		];
	}
}
