<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\PostTypes\Booking;
use DriveBook\Services\Customers;
use DriveBook\Services\Drivers;

defined( 'ABSPATH' ) || exit;

/**
 * REST endpoints for customers and the drivers attached to a booking.
 */
final class CustomersController {

	public static function register(): void {
		$staff = static fn(): bool => current_user_can( \DriveBook\Capabilities::BOOKINGS );

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/customers',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'permission_callback' => $staff,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response(
						Customers::all( sanitize_text_field( (string) $r->get_param( 'search' ) ) )
					),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'create' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/customers/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'show' ],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'update' ],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'delete' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/bookings/(?P<id>\d+)/drivers',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'permission_callback' => $staff,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( Drivers::for_booking( (int) $r['id'] ) ),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'create_driver' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/drivers/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'update_driver' ],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'permission_callback' => $staff,
					'callback'            => [ self::class, 'delete_driver' ],
				],
			]
		);
	}

	public static function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$customer = Customers::find( (int) $request['id'] );

		if ( ! $customer ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Customer not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$customer['history'] = Customers::bookings( $customer['id'] );

		return rest_ensure_response( $customer );
	}

	public static function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$data = self::sanitize_customer( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( '' !== $data['email'] && Customers::find_by_email( $data['email'] ) ) {
			return new \WP_Error( 'drivebook_duplicate_customer', __( 'A customer with this email already exists.', 'crisconnect-car-rental-booking' ), [ 'status' => 409 ] );
		}

		return rest_ensure_response( Customers::find( Customers::create( $data ) ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Customers::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Customer not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize_customer( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$other = Customers::find_by_email( $data['email'] );

		if ( $other && $other['id'] !== $id ) {
			return new \WP_Error( 'drivebook_duplicate_customer', __( 'A customer with this email already exists.', 'crisconnect-car-rental-booking' ), [ 'status' => 409 ] );
		}

		Customers::update( $id, $data );
		Customers::sync_open_bookings( $id );

		return rest_ensure_response( Customers::find( $id ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];

		if ( ! Customers::find( $id ) ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Customer not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		if ( [] !== Customers::bookings( $id ) ) {
			return new \WP_Error( 'drivebook_customer_has_bookings', __( 'This customer has bookings and cannot be deleted.', 'crisconnect-car-rental-booking' ), [ 'status' => 409 ] );
		}

		Customers::delete( $id );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	public static function create_driver( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$booking = get_post( (int) $request['id'] );

		if ( ! $booking || Booking::POST_TYPE !== $booking->post_type || 'publish' !== $booking->post_status ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Booking not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize_driver( $request, $booking->ID );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return rest_ensure_response( Drivers::find( Drivers::create( $booking->ID, $data ) ) );
	}

	public static function update_driver( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$driver = Drivers::find( (int) $request['id'] );

		if ( ! $driver ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Driver not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::sanitize_driver( $request, $driver['booking_id'] );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		Drivers::update( $driver['id'], $data );

		return rest_ensure_response( Drivers::find( $driver['id'] ) );
	}

	public static function delete_driver( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$driver = Drivers::find( (int) $request['id'] );

		if ( ! $driver ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Driver not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		Drivers::delete( $driver['id'] );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	private static function sanitize_customer( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_customer', __( 'Customer name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$email = (string) $request->get_param( 'email' );

		if ( '' !== $email && ! is_email( $email ) ) {
			return new \WP_Error( 'drivebook_invalid_email', __( 'Invalid email address.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$data = [
			'name'  => $name,
			'email' => sanitize_email( $email ),
			'notes' => sanitize_textarea_field( (string) $request->get_param( 'notes' ) ),
		];

		foreach ( [ 'phone', 'nif', 'address', 'country', 'birth_date', 'id_document', 'id_document_expiry', 'id_document_issuer', 'license_number', 'license_issue_date', 'license_expiry' ] as $field ) {
			$data[ $field ] = sanitize_text_field( (string) $request->get_param( $field ) );
		}

		return $data;
	}

	/**
	 * Driver data; refuses a licence that expires before the booking returns.
	 */
	private static function sanitize_driver( \WP_REST_Request $request, int $booking_id ): array|\WP_Error {
		$name    = sanitize_text_field( (string) $request->get_param( 'full_name' ) );
		$license = sanitize_text_field( (string) $request->get_param( 'license_number' ) );

		if ( '' === $name || '' === $license ) {
			return new \WP_Error( 'drivebook_missing_driver', __( 'Driver name and licence number are required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$expiry = sanitize_text_field( (string) $request->get_param( 'license_expiry' ) );
		$return = substr( (string) get_post_meta( $booking_id, Booking::META_RETURN, true ), 0, 10 );

		if ( '' !== $expiry && '' !== $return && $expiry < $return ) {
			return new \WP_Error( 'drivebook_license_expired', __( 'The driving licence expires before the return date.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return [
			'full_name'      => $name,
			'license_number' => $license,
			'license_issue_date' => sanitize_text_field( (string) $request->get_param( 'license_issue_date' ) ),
			'license_expiry' => $expiry,
			'birth_date'     => sanitize_text_field( (string) $request->get_param( 'birth_date' ) ),
			'email'          => sanitize_email( (string) $request->get_param( 'email' ) ),
			'phone'          => sanitize_text_field( (string) $request->get_param( 'phone' ) ),
			'is_primary'     => rest_sanitize_boolean( $request->get_param( 'is_primary' ) ),
		];
	}
}
