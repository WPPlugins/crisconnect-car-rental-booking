<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\PostTypes\Booking;
use DriveBook\PostTypes\Vehicle;
use DriveBook\Services\Availability;
use DriveBook\Services\Pricing;
use DriveBook\Taxonomies;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every route under the /wp-json/drivebook/v1 namespace.
 */
final class Routes {

	public const REST_NAMESPACE = 'drivebook/v1';

	/**
	 * Prices and availability change with every booking, so no host or plugin
	 * cache may keep DriveBook responses (LiteSpeed Cache stores REST GETs by default).
	 */
	public static function no_cache( $response, $handler, \WP_REST_Request $request ) {
		if ( ! is_wp_error( $response ) && str_starts_with( ltrim( $request->get_route(), '/' ), self::REST_NAMESPACE ) ) {
			$response = rest_ensure_response( $response );
			$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
			do_action( 'litespeed_control_set_nocache', 'DriveBook data changes with every booking' );
		}
		return $response;
	}

	public static function register(): void {
		add_filter( 'rest_request_after_callbacks', [ self::class, 'no_cache' ], 10, 3 );

		VehiclesController::register();
		BookingsController::register();
		PublicController::register();
		SettingsController::register();
		LocationsController::register();
		ExtrasController::register();
		TaxesController::register();
		RestrictionsController::register();
		PricingControllers::register();
		CustomersController::register();
		\DriveBook\Features::has( 'team' ) && TeamController::register();
		\DriveBook\Features::has( 'maintenance' ) && MaintenanceController::register();
		\DriveBook\Features::has( 'documents' ) && DocumentsController::register();
		\DriveBook\Features::has( 'damages' ) && DamagesController::register();
		\DriveBook\Features::has( 'contracts' ) && ContractsController::register();
		\DriveBook\Features::has( 'operations' ) && OperationsController::register();
		\DriveBook\Features::has( 'reports' ) && ReportsController::register();
		\DriveBook\Features::has( 'partners' ) && PartnersController::register();
		\DriveBook\Features::has( 'partners' ) && PartnerApiController::register();
		\DriveBook\Features::has( 'invoicing' ) && InvoicesController::register();
		SetupController::register();
		EmailsController::register();
		\DriveBook\Features::has( 'coupons' ) && CouponsController::register();
		\DriveBook\Features::has( 'payments' ) && PaymentsController::register();

		register_rest_route(
			self::REST_NAMESPACE,
			'/status',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => static fn() => rest_ensure_response(
					[
						'plugin'  => 'drivebook',
						'version' => DRIVEBOOK_VERSION,
					]
				),
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/quote',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'quote' ],
				'args'                => [
					'vehicle_id' => [
						'required' => true,
						'type'     => 'integer',
					],
					'pickup'     => [
						'required' => true,
						'type'     => 'string',
					],
					'return'     => [
						'required' => true,
						'type'     => 'string',
					],
					'exclude'    => [
						'required' => false,
						'type'     => 'integer',
					],
					'pickup_location' => [
						'required' => false,
						'type'     => 'integer',
					],
					'return_location' => [
						'required' => false,
						'type'     => 'integer',
					],
					'extras' => [
						'required' => false,
						'type'     => 'string',
					],
					'price_type' => [
						'required' => false,
						'type'     => 'integer',
					],
					'coupon' => [
						'required' => false,
						'type'     => 'string',
					],
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/stats',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				'callback'            => [ self::class, 'stats' ],
			]
		);
	}

	public static function quote( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$vehicle = get_post( (int) $request['vehicle_id'] );

		if ( ! $vehicle || Vehicle::POST_TYPE !== $vehicle->post_type || 'publish' !== $vehicle->post_status ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$pickup = self::parse_date( (string) $request['pickup'] );
		$return = self::parse_date( (string) $request['return'] );

		if ( ! $pickup || ! $return || $return <= $pickup ) {
			return new \WP_Error( 'drivebook_invalid_dates', __( 'Invalid pickup/return dates.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$exclude = $request['exclude'] ? (int) $request['exclude'] : null;

		return rest_ensure_response(
			array_merge(
				[
					'vehicle_id' => $vehicle->ID,
					'available'  => Availability::is_available( $vehicle->ID, $pickup, $return, $exclude ),
				],
				Pricing::quote(
					$vehicle->ID,
					$pickup,
					$return,
					absint( (string) $request->get_param( 'pickup_location' ) ),
					absint( (string) $request->get_param( 'return_location' ) ),
					// "9,13" or with quantities "13:2,9:1".
					\DriveBook\Services\Extras::quantities( array_reduce( array_filter( explode( ',', (string) $request->get_param( 'extras' ) ) ), static function ( array $map, string $item ): array {
						[ $id, $qty ] = array_pad( array_map( 'absint', explode( ':', trim( $item ) ) ), 2, 1 );
						if ( $id > 0 ) {
							$map[ $id ] = max( $map[ $id ] ?? 0, $qty ?: 1 );
						}
						return $map;
					}, [] ) ),
					absint( (string) $request->get_param( 'price_type' ) ),
					(string) $request->get_param( 'coupon' ),
					$exclude ? (int) ( ( (array) get_post_meta( $exclude, Booking::META_QUOTE, true ) )['coupon']['id'] ?? 0 ) : 0
				)
			)
		);
	}

	private static function parse_date( string $value ): ?\DateTimeImmutable {
		try {
			return new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception ) {
			return null;
		}
	}

	public static function stats(): \WP_REST_Response {
		$vehicles = wp_count_posts( Vehicle::POST_TYPE );
		$bookings = wp_count_posts( Booking::POST_TYPE );

		$categories = wp_count_terms(
			[
				'taxonomy'   => Taxonomies::CATEGORY,
				'hide_empty' => false,
			]
		);

		return rest_ensure_response(
			[
				'vehicles'   => (int) $vehicles->publish + (int) $vehicles->draft,
				'bookings'   => (int) $bookings->publish + (int) $bookings->draft + (int) $bookings->pending,
				'categories' => is_wp_error( $categories ) ? 0 : (int) $categories,
			]
		);
	}
}
