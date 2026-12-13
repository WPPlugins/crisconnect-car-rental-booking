<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Services\Taxes;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for tax rates. Reads for staff, writes for admins.
 */
final class TaxesController {

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/taxes',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Taxes::all() ),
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
			'/taxes/(?P<id>\d+)',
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

		$id = Taxes::create( $data['name'], $data['rate'], $data['is_default'] );

		return rest_ensure_response( Taxes::find( $id ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Taxes::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Tax rate not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		Taxes::update( $id, $data['name'], $data['rate'], $data['is_default'] );

		return rest_ensure_response( Taxes::find( $id ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Taxes::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Tax rate not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		Taxes::delete( $id );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	private static function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_name', __( 'Tax name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return [
			'name'       => $name,
			'rate'       => max( 0, (float) $request->get_param( 'rate' ) ),
			'is_default' => rest_sanitize_boolean( $request->get_param( 'is_default' ) ),
		];
	}
}
