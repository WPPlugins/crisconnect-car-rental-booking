<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Services\Extras;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for bookable extras. Reads for staff, writes for admins.
 */
final class ExtrasController {

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/extras',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => static fn() => rest_ensure_response( Extras::all() ),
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
			'/extras/(?P<id>\d+)',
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

		$id = Extras::create( $data['name'], $data['price'], $data['price_type'], $data['more'] );

		return rest_ensure_response( Extras::find( $id ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Extras::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Extra not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		Extras::update( $id, $data['name'], $data['price'], $data['price_type'], $data['more'] );

		return rest_ensure_response( Extras::find( $id ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Extras::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Extra not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		Extras::delete( $id );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	private static function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_name', __( 'Extra name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$price_type = sanitize_key( (string) $request->get_param( 'price_type' ) );

		return [
			'name'       => $name,
			'price'      => max( 0, (float) $request->get_param( 'price' ) ),
			'price_type' => in_array( $price_type, Extras::PRICE_TYPES, true ) ? $price_type : 'per_day',
			'more'       => array_filter(
				[
					'tax_rate' => $request->has_param( 'tax_rate' ) ? ( '' === (string) $request->get_param( 'tax_rate' ) || null === $request->get_param( 'tax_rate' ) ? null : (float) $request->get_param( 'tax_rate' ) ) : 'skip',
					'is_fee'   => $request->has_param( 'is_fee' ) ? rest_sanitize_boolean( $request->get_param( 'is_fee' ) ) : 'skip',
					'max_price' => $request->has_param( 'max_price' ) ? $request->get_param( 'max_price' ) : 'skip',
					'mandatory' => $request->has_param( 'mandatory' ) ? rest_sanitize_boolean( $request->get_param( 'mandatory' ) ) : 'skip',
					'vehicles'  => $request->has_param( 'vehicles' ) ? (array) $request->get_param( 'vehicles' ) : 'skip',
					'multiple'  => $request->has_param( 'multiple' ) ? rest_sanitize_boolean( $request->get_param( 'multiple' ) ) : 'skip',
					'image_id'  => $request->has_param( 'image_id' ) ? $request->get_param( 'image_id' ) : 'skip',
				],
				static fn( $v ): bool => 'skip' !== $v
			),
		];
	}
}
