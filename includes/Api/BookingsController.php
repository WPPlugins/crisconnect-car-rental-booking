<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\PostTypes\Booking;
use DriveBook\PostTypes\Vehicle;
use DriveBook\Services\Availability;
use DriveBook\Services\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for bookings. Backs the admin app; the public booking
 * form (M4) will create pending bookings through the same pipeline.
 */
final class BookingsController {

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/bookings',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'index' ],
					'permission_callback' => [ self::class, 'can_view' ],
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
			'/bookings/(?P<id>\d+)',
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

	public static function can_view(): bool {
		return current_user_can( \DriveBook\Capabilities::ACCESS );
	}

	public static function can_manage(): bool {
		return current_user_can( \DriveBook\Capabilities::BOOKINGS );
	}

	public static function index(): \WP_REST_Response {
		$posts = get_posts(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
				'meta_key'    => Booking::META_PICKUP, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'orderby'     => 'meta_value',
				'order'       => 'DESC',
			]
		);

		return rest_ensure_response( array_map( [ self::class, 'item' ], $posts ) );
	}

	public static function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$data = self::validate( $request );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$post_id = \DriveBook\Services\Bookings::create( $data );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		return rest_ensure_response( self::item( get_post( $post_id ) ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Booking not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$data = self::validate( $request, $post->ID );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( $data['customer_name'] !== $post->post_title ) {
			wp_update_post(
				[
					'ID'         => $post->ID,
					'post_title' => $data['customer_name'],
				]
			);
		}

		\DriveBook\Services\Bookings::persist( $post->ID, $data );

		/**
		 * Fires after a booking is updated.
		 *
		 * @param int   $post_id Booking post ID.
		 * @param array $data Sanitized booking data.
		 */
		do_action( 'drivebook_booking_updated', $post->ID, $data );

		return rest_ensure_response( self::item( get_post( $post->ID ) ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Booking not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		wp_trash_post( $post->ID );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	private static function find( int $id ): ?\WP_Post {
		$post = get_post( $id );

		return $post && Booking::POST_TYPE === $post->post_type && 'publish' === $post->post_status ? $post : null;
	}

	/**
	 * Validates the request and returns the sanitized booking data,
	 * including the locked-in total from the pricing engine.
	 */
	private static function validate( \WP_REST_Request $request, ?int $exclude_booking_id = null ): array|\WP_Error {
		$customer = (array) $request->get_param( 'customer' );
		$name     = sanitize_text_field( (string) ( $customer['name'] ?? '' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'drivebook_missing_customer', __( 'Customer name is required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$vehicle = get_post( (int) $request->get_param( 'vehicle_id' ) );

		if ( ! $vehicle || Vehicle::POST_TYPE !== $vehicle->post_type || 'publish' !== $vehicle->post_status ) {
			return new \WP_Error( 'drivebook_invalid_vehicle', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$pickup = self::parse_date( (string) $request->get_param( 'pickup' ) );
		$return = self::parse_date( (string) $request->get_param( 'return' ) );

		if ( ! $pickup || ! $return || $return <= $pickup ) {
			return new \WP_Error( 'drivebook_invalid_dates', __( 'Invalid pickup/return dates.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$pickup_location = absint( (string) $request->get_param( 'pickup_location' ) );
		$return_location = absint( (string) $request->get_param( 'return_location' ) );

		foreach ( [ $pickup_location, $return_location ] as $location_id ) {
			if ( $location_id > 0 && ! \DriveBook\Services\Locations::find( $location_id ) ) {
				return new \WP_Error( 'drivebook_invalid_location', __( 'Location not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}
		}

		$extra_ids = array_filter( array_map( 'absint', (array) $request->get_param( 'extras' ) ) );

		foreach ( $extra_ids as $extra_id ) {
			if ( ! \DriveBook\Services\Extras::find( $extra_id ) ) {
				return new \WP_Error( 'drivebook_invalid_extra', __( 'Extra not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}
		}

		$price_type_id = absint( (string) $request->get_param( 'price_type' ) );

		if ( $price_type_id > 0 && ! \DriveBook\Services\PriceTypes::find( $price_type_id ) ) {
			return new \WP_Error( 'drivebook_invalid_price_type', __( 'Price type not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$partner_id = $request->get_param( 'partner_id' );

		if ( null !== $partner_id && absint( (string) $partner_id ) > 0 && \DriveBook\Features::has( 'partners' ) && ! \DriveBook\Services\Partners::find( absint( (string) $partner_id ) ) ) {
			return new \WP_Error( 'drivebook_invalid_partner', __( 'Partner not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$status = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'pending' ) );

		if ( ! in_array( $status, Booking::STATUSES, true ) ) {
			return new \WP_Error( 'drivebook_invalid_status', __( 'Invalid booking status.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		if (
			in_array( $status, Booking::BLOCKING_STATUSES, true )
			&& ! Availability::is_available( $vehicle->ID, $pickup, $return, $exclude_booking_id )
		) {
			return new \WP_Error(
				'drivebook_unavailable',
				__( 'The vehicle is not available in this period.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 409 ]
			);
		}

		$stored = $exclude_booking_id ? get_post_meta( $exclude_booking_id, Booking::META_QUOTE, true ) : null;

		// Moving a booking to another vehicle (calendar drag) keeps the agreed price.
		$quote = rest_sanitize_boolean( $request->get_param( 'keep_price' ) ) && is_array( $stored ) && $stored
			? array_merge(
				$stored,
				[
					'extras'       => (array) get_post_meta( $exclude_booking_id, Booking::META_EXTRAS, true ),
					'tax'          => get_post_meta( $exclude_booking_id, Booking::META_TAX, true ) ?: null,
					'price_type'   => get_post_meta( $exclude_booking_id, Booking::META_PRICE_TYPE, true ) ?: null,
					'deposit'      => (float) get_post_meta( $exclude_booking_id, Booking::META_DEPOSIT, true ),
					'total'        => (float) get_post_meta( $exclude_booking_id, Booking::META_TOTAL, true ),
					'coupon_error' => '',
				]
			)
			: Pricing::quote(
				$vehicle->ID,
				$pickup,
				$return,
				$pickup_location,
				$return_location,
				$extra_ids,
				$price_type_id,
				(string) $request->get_param( 'coupon' ),
				(int) ( ( is_array( $stored ) ? $stored : [] )['coupon']['id'] ?? 0 )
			);

		if ( '' !== $quote['coupon_error'] ) {
			return new \WP_Error( 'drivebook_invalid_coupon', $quote['coupon_error'], [ 'status' => 400 ] );
		}

		$data = [
			'quote'           => $quote,
			'extras'          => $quote['extras'],
			'tax'             => $quote['tax'],
			'price_type'      => $quote['price_type'],
			'deposit'         => $quote['deposit'],
			'customer_name'   => $name,
			'customer_email'  => sanitize_email( (string) ( $customer['email'] ?? '' ) ),
			'customer_phone'  => sanitize_text_field( (string) ( $customer['phone'] ?? '' ) ),
			'customer_nif'    => sanitize_text_field( (string) ( $customer['nif'] ?? '' ) ),
			// Typed by staff in the booking form: set on the customer record. Only filled values: a stale copy
			// of the booking (calendar drag, two tabs) must never clear documents recorded meanwhile.
			'customer_fields' => array_filter(
				array_map(
					static fn( $v ): string => sanitize_text_field( (string) $v ),
					array_intersect_key( array_filter( $customer, 'is_scalar' ), array_flip( [ 'address', 'country', 'id_document', 'id_document_expiry', 'id_document_issuer', 'birth_place' ] ) )
				),
				'strlen'
			),
			'vehicle_id'      => $vehicle->ID,
			'pickup'          => $pickup->format( 'Y-m-d H:i:s' ),
			'return'          => $return->format( 'Y-m-d H:i:s' ),
			'pickup_location' => $pickup_location,
			'return_location' => $return_location,
			'status'          => $status,
			'notes'           => sanitize_textarea_field( (string) $request->get_param( 'notes' ) ),
			'total'           => (float) $quote['total'],
		];

		// Agreed total typed by staff: replaces the calculated price (VAT taken from it as included).
		$agreed = $request->get_param( 'total' );

		if ( null !== $agreed && '' !== $agreed && is_numeric( $agreed ) && (float) $agreed >= 0 && abs( (float) $agreed - $data['total'] ) > 0.004 ) {
			$total = round( (float) $agreed, 2 );
			$tax   = \DriveBook\Services\Taxes::apply( $total );

			if ( $tax ) {
				$tax['amount']   = round( $total * $tax['rate'] / ( 100 + $tax['rate'] ), 2 );
				$tax['included'] = true;
			}

			$data['total'] = $total;
			$data['tax']   = $tax;
			$data['quote'] = array_merge( $data['quote'], [ 'total' => $total, 'tax' => $tax, 'manual_total' => true ] );
		}

		if ( null !== $partner_id ) {
			$data['partner_id'] = absint( (string) $partner_id );
		}

		if ( null !== $request->get_param( 'flight' ) ) {
			$data['flight'] = (string) $request->get_param( 'flight' );
		}

		foreach ( [ 'pickup_address', 'return_address' ] as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$data[ $key ] = (string) $request->get_param( $key );
			}
		}

		if ( null !== $request->get_param( 'language' ) ) {
			$data['language'] = (string) $request->get_param( 'language' );
		}

		return $data;
	}

	/**
	 * Booking as returned by the API, minus the customer data the current
	 * user may not see: without booking access only the name stays (the
	 * calendar needs it); the phone is kept for staff doing deliveries.
	 * Commission amounts are finance data.
	 */
	private static function item( \WP_Post $post ): array {
		$item = self::full_item( $post );

		if ( ! current_user_can( \DriveBook\Capabilities::FINANCE ) ) {
			$item['commission'] = null;
		}

		if ( current_user_can( \DriveBook\Capabilities::BOOKINGS ) ) {
			return $item;
		}

		$item['customer'] = [
			'name'  => $item['customer']['name'],
			'email' => '',
			'phone' => current_user_can( \DriveBook\Capabilities::DELIVERIES ) ? $item['customer']['phone'] : '',
			'nif'   => '',
		];
		$item['notes'] = '';

		return $item;
	}

	private static function full_item( \WP_Post $post ): array {
		$vehicle_id = (int) get_post_meta( $post->ID, Booking::META_VEHICLE, true );

		$pickup_location = (int) get_post_meta( $post->ID, Booking::META_PICKUP_LOCATION, true );
		$return_location = (int) get_post_meta( $post->ID, Booking::META_RETURN_LOCATION, true );

		$location_name = static function ( int $id ): string {
			$location = $id > 0 ? \DriveBook\Services\Locations::find( $id ) : null;

			return $location ? $location['name'] : '';
		};

		$extras     = get_post_meta( $post->ID, Booking::META_EXTRAS, true );
		$tax        = get_post_meta( $post->ID, Booking::META_TAX, true );
		$price_type = get_post_meta( $post->ID, Booking::META_PRICE_TYPE, true );

		return [
			'tax'                  => is_array( $tax ) && $tax ? $tax : null,
			'price_type'           => is_array( $price_type ) && $price_type ? $price_type : null,
			'deposit'              => (float) get_post_meta( $post->ID, Booking::META_DEPOSIT, true ),
			'pickup_location'      => $pickup_location,
			'pickup_location_name' => $location_name( $pickup_location ),
			'return_location'      => $return_location,
			'return_location_name' => $location_name( $return_location ),
			'extras'               => is_array( $extras ) ? array_values( $extras ) : [],
			'id'           => $post->ID,
			'created'      => $post->post_date,
			'customer_id'  => (int) get_post_meta( $post->ID, Booking::META_CUSTOMER_ID, true ),
			'paid'         => \DriveBook\Features::has( 'payments' ) ? \DriveBook\Services\Payments::paid( $post->ID ) : 0.0,
			'fuel_charge'  => \DriveBook\Features::has( 'operations' ) ? \DriveBook\Services\Operations::fuel_charge( $post->ID ) : null,
			'partner_id'   => (int) get_post_meta( $post->ID, Booking::META_PARTNER, true ),
			'coupon'       => ( static function ( mixed $q ): ?array {
				return is_array( $q ) && ! empty( $q['coupon'] ) ? [ 'code' => (string) $q['coupon']['code'], 'amount' => (float) $q['coupon']['amount'] ] : null;
			} )( get_post_meta( $post->ID, Booking::META_QUOTE, true ) ),
			'commission'   => ( static function ( mixed $c ): ?array {
				return is_array( $c ) && $c ? $c : null;
			} )( get_post_meta( $post->ID, Booking::META_COMMISSION, true ) ),
			'contract'     => ( static function ( ?array $c ): ?array {
				return $c ? [ 'id' => $c['id'], 'number' => $c['number'], 'status' => $c['status'] ] : null;
			} )( \DriveBook\Features::has( 'contracts' ) ? \DriveBook\Services\Contracts::for_booking( $post->ID ) : null ),
			'customer'     => [
				'name'  => (string) get_post_meta( $post->ID, Booking::META_CUSTOMER_NAME, true ),
				'email' => (string) get_post_meta( $post->ID, Booking::META_CUSTOMER_EMAIL, true ),
				'phone' => (string) get_post_meta( $post->ID, Booking::META_CUSTOMER_PHONE, true ),
				'nif'   => (string) get_post_meta( $post->ID, Booking::META_CUSTOMER_NIF, true ),
			] + array_intersect_key(
				(array) \DriveBook\Services\Customers::find( (int) get_post_meta( $post->ID, Booking::META_CUSTOMER_ID, true ) ),
				array_flip( [ 'address', 'country', 'id_document', 'id_document_expiry', 'id_document_issuer', 'birth_place' ] )
			),
			'vehicle_id'   => $vehicle_id,
			'segments'     => self::segments( $post->ID, $vehicle_id ),
			'vehicle_name' => $vehicle_id && get_post( $vehicle_id ) ? \DriveBook\Services\Fleet::title( $vehicle_id ) : '',
			'vehicle_mileage' => (int) get_post_meta( $vehicle_id, \DriveBook\Services\Fleet::META_MILEAGE, true ),
			'emails'       => \DriveBook\Services\Email::log( $post->ID ),
			'pickup'       => (string) get_post_meta( $post->ID, Booking::META_PICKUP, true ),
			'return'       => (string) get_post_meta( $post->ID, Booking::META_RETURN, true ),
			'status'       => (string) get_post_meta( $post->ID, Booking::META_STATUS, true ),
			'notes'        => (string) get_post_meta( $post->ID, Booking::META_NOTES, true ),
			'flight'       => (string) get_post_meta( $post->ID, Booking::META_FLIGHT, true ),
			'pickup_address' => (string) get_post_meta( $post->ID, Booking::META_PICKUP_ADDRESS, true ),
			'return_address' => (string) get_post_meta( $post->ID, Booking::META_RETURN_ADDRESS, true ),
			'language'     => \DriveBook\I18n::booking_language( $post->ID ),
			'total'        => (float) get_post_meta( $post->ID, Booking::META_TOTAL, true ),
		];
	}

	/**
	 * Car stretches for a booking whose vehicle was swapped mid-rental
	 * (null when it never was): the calendar draws one bar per stretch.
	 */
	private static function segments( int $post_id, int $vehicle_id ): ?array {
		$swaps = array_filter( (array) get_post_meta( $post_id, Booking::META_SWAPS, true ), 'is_array' );

		if ( ! $swaps ) {
			return null;
		}

		$segments = [];
		$cursor   = (string) get_post_meta( $post_id, Booking::META_PICKUP, true );

		foreach ( $swaps as $swap ) {
			$at         = max( $cursor, (string) $swap['at'] ); // A swap before pickup leaves an empty first stretch.
			$segments[] = [ 'vehicle_id' => (int) $swap['from'], 'from' => $cursor, 'to' => $at ];
			$cursor     = $at;
		}

		$segments[] = [ 'vehicle_id' => $vehicle_id, 'from' => $cursor, 'to' => (string) get_post_meta( $post_id, Booking::META_RETURN, true ) ];

		return $segments;
	}

	private static function parse_date( string $value ): ?\DateTimeImmutable {
		try {
			return new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception ) {
			return null;
		}
	}
}
