<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Services\Locations;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for pickup/return locations. Reads for staff, writes for admins.
 */
final class LocationsController {

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/locations',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Locations::all() ),
					'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, 'create' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/locations/fees',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Locations::pair_fees() ),
					'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( Locations::save_pair_fees( (array) $r->get_param( 'fees' ) ) ),
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/locations/out-of-hours',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Locations::out_of_hours() ),
					'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( Locations::save_out_of_hours( (array) $r->get_json_params() ?: $r->get_params() ) ),
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/locations/date-fee',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Locations::date_fee() ),
					'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( Locations::save_date_fee( (array) $r->get_json_params() ?: $r->get_params() ) ),
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/locations/fee-promo',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Locations::fee_promo() ),
					'permission_callback' => static fn(): bool => current_user_can( \DriveBook\Capabilities::ACCESS ),
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( Locations::save_fee_promo( (array) $r->get_json_params() ?: $r->get_params() ) ),
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/locations/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ self::class, 'update' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);
	}

	public static function can_manage(): bool {
		return current_user_can( \DriveBook\Capabilities::SETTINGS );
	}

	public static function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$data = self::sanitize( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$id = Locations::create( $data );

		return rest_ensure_response( Locations::find( $id ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Locations::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Location not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		Locations::update( $id, $data );

		return rest_ensure_response( Locations::find( $id ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Locations::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Location not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		Locations::delete( $id );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	private static function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_name', __( 'Location name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$coord = static function ( mixed $value ): ?float {
			return null === $value || '' === $value ? null : (float) $value;
		};

		return [
			'name'        => $name,
			'address'     => sanitize_text_field( (string) $request->get_param( 'address' ) ),
			'one_way_fee' => max( 0, (float) $request->get_param( 'one_way_fee' ) ),
			'latitude'    => $coord( $request->get_param( 'latitude' ) ),
			'longitude'   => $coord( $request->get_param( 'longitude' ) ),
			'description' => sanitize_textarea_field( (string) $request->get_param( 'description' ) ),
			'dropoffs'    => array_filter( array_map( 'absint', (array) $request->get_param( 'dropoffs' ) ) ),
			'address_required' => rest_sanitize_boolean( $request->get_param( 'address_required' ) ),
		];
	}
}
