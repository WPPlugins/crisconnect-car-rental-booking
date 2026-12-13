<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Services\Restrictions;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for rental restrictions. Reads for staff, writes for admins.
 */
final class RestrictionsController {

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/restrictions',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Restrictions::all() ),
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
			'/restrictions/(?P<id>\d+)',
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

		$id = Restrictions::create( $data );

		return rest_ensure_response( Restrictions::find( $id ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Restrictions::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Restriction not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		Restrictions::update( $id, $data );

		return rest_ensure_response( Restrictions::find( $id ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Restrictions::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Restriction not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		Restrictions::delete( $id );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	private static function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_name', __( 'Restriction name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$from = (string) $request->get_param( 'date_from' );
		$to   = (string) $request->get_param( 'date_to' );

		$valid = static fn( string $d ): bool => (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d );

		if ( ! $valid( $from ) || ! $valid( $to ) || $to < $from ) {
			return new \WP_Error( 'drivebook_invalid_dates', __( 'Invalid restriction dates.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return [
			'name'       => $name,
			'date_from'  => $from,
			'date_to'    => $to,
			'min_days'   => absint( (string) $request->get_param( 'min_days' ) ),
			'max_days'   => absint( (string) $request->get_param( 'max_days' ) ),
			'vehicle_id' => absint( (string) $request->get_param( 'vehicle_id' ) ),
		];
	}
}
