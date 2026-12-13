<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\PostTypes\Booking;
use DriveBook\PostTypes\Vehicle;
use DriveBook\Services\Availability;
use DriveBook\Services\Bookings;
use DriveBook\Services\Extras;
use DriveBook\Services\Locations;
use DriveBook\Services\Partners;
use DriveBook\Services\Pricing;
use DriveBook\Services\Restrictions;
use DriveBook\Taxonomies;

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoints for the booking form: search available vehicles
 * for a period and submit a booking request (always "pending").
 */
final class PublicController {

	/** Vehicle meta exposed publicly. The license plate stays private. */
	private const PUBLIC_META = [ 'brand', 'model', 'transmission', 'fuel', 'seats', 'doors', 'luggage', 'deposit' ];

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/vehicles',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'vehicles' ],
				'args'                => [
					'pickup' => [
						'required' => true,
						'type'     => 'string',
					],
					'return' => [
						'required' => true,
						'type'     => 'string',
					],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/locations',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => static fn() => rest_ensure_response( Locations::all() ),
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/models',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'models' ],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/extras',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				// With ?vehicle_id=: only the extras that vehicle can have.
				'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( absint( (string) $r->get_param( 'vehicle_id' ) ) ? Extras::applicable( absint( (string) $r->get_param( 'vehicle_id' ) ) ) : Extras::all() ),
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/partner-code',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => static function ( \WP_REST_Request $r ) {
					$partner = \DriveBook\Features::has( 'partners' ) ? Partners::find_by_code( (string) $r->get_param( 'code' ) ) : null;

					return rest_ensure_response( [ 'valid' => (bool) $partner, 'name' => $partner ? $partner['name'] : '' ] );
				},
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/price-types',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => static fn() => rest_ensure_response( \DriveBook\Services\PriceTypes::all() ),
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/public/bookings',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'create_booking' ],
			]
		);
	}

	public static function vehicles( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$pickup = self::parse_date( (string) $request['pickup'] );
		$return = self::parse_date( (string) $request['return'] );

		if ( ! $pickup || ! $return || $return <= $pickup ) {
			return new \WP_Error( 'drivebook_invalid_dates', __( 'Invalid pickup/return dates.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$posts = get_posts(
			[
				'post_type'   => Vehicle::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			]
		);

		$pickup_location = absint( (string) $request->get_param( 'pickup_location' ) );
		$return_location = absint( (string) $request->get_param( 'return_location' ) );

		if ( ! Locations::dropoff_allowed( $pickup_location, $return_location ) ) {
			return new \WP_Error(
				'drivebook_invalid_dropoff',
				__( 'Drop-off at that location is not available for this pickup location.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 400 ]
			);
		}

		$days      = Pricing::rental_days( $pickup, $return );
		$available = [];
		$coupon    = (string) $request->get_param( 'coupon' );

		// An invalid coupon does not hide the fleet: each quote keeps the normal price and says why in coupon_error.

		foreach ( $posts as $post ) {
			if ( null !== Restrictions::check( $post->ID, $pickup, $return, $days ) ) {
				continue;
			}

			if ( ! Availability::is_available( $post->ID, $pickup, $return ) ) {
				continue;
			}

			$meta = [];
			foreach ( self::PUBLIC_META as $key ) {
				$meta[ $key ] = (string) get_post_meta( $post->ID, "_drivebook_{$key}", true );
			}

			$terms = get_the_terms( $post->ID, Taxonomies::CATEGORY );

			$available[] = array_merge(
				[
					'id'         => $post->ID,
					'model_id'   => self::model_id( $post->ID ),
					'name'       => $post->post_title,
					'meta'       => $meta,
				],
				self::content( $post->ID ),
				[
					'categories' => is_array( $terms ) ? array_values( wp_list_pluck( $terms, 'name' ) ) : [],
					'thumbnail'  => get_the_post_thumbnail_url( $post->ID, 'medium_large' ) ?: null,
					'photos'     => \DriveBook\Services\Fleet::photos( $post->ID ),
				],
				Pricing::quote( $post->ID, $pickup, $return, $pickup_location, $return_location, [], 0, $coupon )
			);
		}

		return rest_ensure_response( rest_sanitize_boolean( $request->get_param( 'group' ) ) ? self::by_group( $available, $posts ) : $available );
	}

	/**
	 * One row per model: the first free unit stands for it, with how many units
	 * the model has and how many are free. Vehicles without a model stay one per row.
	 */
	private static function by_group( array $available, array $posts ): array {
		$units = [];
		foreach ( $posts as $post ) {
			$group = trim( (string) get_post_meta( $post->ID, '_drivebook_group', true ) );
			if ( '' !== $group && 'inactive' !== \DriveBook\Services\Fleet::status( $post->ID ) ) {
				$units[ $group ] = ( $units[ $group ] ?? 0 ) + 1;
			}
		}

		$rows = [];
		foreach ( $available as $row ) {
			$key = '' === $row['group'] ? 'unit-' . $row['id'] : 'group-' . $row['group'];
			if ( isset( $rows[ $key ] ) ) {
				++$rows[ $key ]['available_units'];
				continue;
			}
			$rows[ $key ] = $row + [
				'units'           => '' === $row['group'] ? 1 : ( $units[ $row['group'] ] ?? 1 ),
				'available_units' => 1,
			];
		}

		return array_values( $rows );
	}

	/** Published, not inactive units with this model ("" = only this vehicle), oldest first. */
	private static function units_of( int $vehicle_id ): array {
		$group = trim( (string) get_post_meta( $vehicle_id, '_drivebook_group', true ) );
		if ( '' === $group ) {
			return [ $vehicle_id ];
		}
		$ids = get_posts( [ 'post_type' => Vehicle::POST_TYPE, 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => '_drivebook_group', 'meta_value' => $group ] );

		return array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => 'inactive' !== \DriveBook\Services\Fleet::status( $id ) ) ) ?: [ $vehicle_id ];
	}

	/** Stable number of a model: its oldest unit. A booking for it goes to whichever unit is free. */
	public static function model_id( int $vehicle_id ): int {
		return min( self::units_of( $vehicle_id ) );
	}

	/**
	 * The fleet without dates (catalogue pages, "from X a day"): one row per model,
	 * with what the customer reads and the lowest daily rate of its units.
	 */
	public static function models(): \WP_REST_Response {
		$rows = [];
		foreach ( get_posts( [ 'post_type' => Vehicle::POST_TYPE, 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC' ] ) as $post ) {
			if ( 'inactive' === \DriveBook\Services\Fleet::status( $post->ID ) ) {
				continue;
			}
			$model = self::model_id( $post->ID );
			if ( isset( $rows[ $model ] ) ) {
				continue;
			}
			$units = self::units_of( $post->ID );
			$lead  = get_post( $model );
			$meta  = [];
			foreach ( self::PUBLIC_META as $key ) {
				$meta[ $key ] = (string) get_post_meta( $model, "_drivebook_{$key}", true );
			}
			$terms          = get_the_terms( $model, Taxonomies::CATEGORY );
			$content        = self::content( $model );
			$rows[ $model ] = array_merge(
				[
					'model_id'   => $model,
					'name'       => '' !== $content['group'] ? $content['group'] : $lead->post_title,
					'meta'       => $meta,
					'categories' => is_array( $terms ) ? array_values( wp_list_pluck( $terms, 'name' ) ) : [],
					'thumbnail'  => get_the_post_thumbnail_url( $model, 'medium_large' ) ?: null,
					'photos'     => \DriveBook\Services\Fleet::photos( $model ),
					'units'      => count( $units ),
					// "From X a day": the lowest a day can cost (prices by duration and duration discounts, up to 30 days)
					'daily_rate' => min( array_map( [ Pricing::class, 'lowest_daily_rate' ], $units ) ),
				],
				$content
			);
		}

		return rest_ensure_response( array_values( $rows ) );
	}

	/** Another published unit with the same model that is free for these dates. */
	private static function free_unit_of_group( int $vehicle_id, \DateTimeImmutable $pickup, \DateTimeImmutable $return ): ?\WP_Post {
		$group = trim( (string) get_post_meta( $vehicle_id, '_drivebook_group', true ) );
		if ( '' === $group ) {
			return null;
		}

		foreach ( get_posts( [ 'post_type' => Vehicle::POST_TYPE, 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => '_drivebook_group', 'meta_value' => $group ] ) as $post ) {
			if ( $post->ID !== $vehicle_id && 'inactive' !== \DriveBook\Services\Fleet::status( $post->ID ) && Availability::is_available( $post->ID, $pickup, $return ) ) {
				return $post;
			}
		}

		return null;
	}

	/**
	 * What the customer reads about a vehicle: its model (units with the same
	 * model are one choice), the category line, one feature per line, the description.
	 */
	public static function content( int $vehicle_id ): array {
		$get = static fn( string $key ): string => trim( (string) get_post_meta( $vehicle_id, "_drivebook_{$key}", true ) );

		return [
			'group'       => $get( 'group' ),
			'summary'     => $get( 'summary' ),
			'features'    => array_values( array_filter( array_map( 'trim', explode( "\n", $get( 'features' ) ) ), 'strlen' ) ),
			'description' => $get( 'description' ),
		];
	}

	public static function create_booking( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		// Honeypot: bots fill every field. Pretend success, create nothing.
		if ( '' !== (string) $request->get_param( 'website' ) ) {
			return rest_ensure_response( [ 'ok' => true ] );
		}

		// Rate limit per IP: pending requests block the calendar, so an
		// unthrottled bot could lock the whole fleet with fake bookings.
		if ( ! self::within_rate_limit() ) {
			return new \WP_Error(
				'drivebook_rate_limited',
				__( 'Too many booking requests. Please try again later.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 429 ]
			);
		}

		$customer = (array) $request->get_param( 'customer' );
		$name     = sanitize_text_field( (string) ( $customer['name'] ?? '' ) );
		$email    = sanitize_email( (string) ( $customer['email'] ?? '' ) );

		if ( '' === $name || ! is_email( $email ) ) {
			return new \WP_Error( 'drivebook_missing_customer', __( 'Name and a valid email are required.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$details = self::customer_details( $customer, rest_sanitize_boolean( $request->get_param( 'terms_accepted' ) ) );

		if ( is_wp_error( $details ) ) {
			return $details;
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

		// Same model, another free unit: the customer chose the model, not the plate.
		if ( ! Availability::is_available( $vehicle->ID, $pickup, $return ) ) {
			$vehicle = self::free_unit_of_group( $vehicle->ID, $pickup, $return ) ?? $vehicle;
		}

		if ( ! Availability::is_available( $vehicle->ID, $pickup, $return ) ) {
			return new \WP_Error(
				'drivebook_unavailable',
				__( 'Sorry, this vehicle was just booked for that period. Please pick another vehicle or dates.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 409 ]
			);
		}

		$pickup_location = absint( (string) $request->get_param( 'pickup_location' ) );
		$return_location = absint( (string) $request->get_param( 'return_location' ) );

		foreach ( [ $pickup_location, $return_location ] as $location_id ) {
			if ( $location_id > 0 && ! Locations::find( $location_id ) ) {
				return new \WP_Error( 'drivebook_invalid_location', __( 'Location not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}
		}

		if ( ! Locations::dropoff_allowed( $pickup_location, $return_location ) ) {
			return new \WP_Error(
				'drivebook_invalid_dropoff',
				__( 'Drop-off at that location is not available for this pickup location.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 400 ]
			);
		}

		// Locations without a counter: the car goes to the customer's hotel or address, so it is required.
		$addresses = [];
		foreach ( [ 'pickup' => $pickup_location, 'return' => $return_location ] as $key => $location_id ) {
			$addresses[ $key ] = mb_substr( sanitize_text_field( (string) $request->get_param( "{$key}_address" ) ), 0, 160 );
			$location          = $location_id ? Locations::find( $location_id ) : null;
			if ( $location && $location['address_required'] && '' === $addresses[ $key ] ) {
				return new \WP_Error( 'drivebook_address_required', __( 'Tell us the hotel or address where we deliver and collect the car.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}
		}

		$restriction_error = Restrictions::check(
			$vehicle->ID,
			$pickup,
			$return,
			Pricing::rental_days( $pickup, $return )
		);

		if ( null !== $restriction_error ) {
			return new \WP_Error( 'drivebook_restricted', $restriction_error, [ 'status' => 400 ] );
		}

		// A list of IDs, or {id: quantity} for more than one (e.g. two child seats).
		$extra_qty = Extras::quantities( (array) $request->get_param( 'extras' ) );

		foreach ( array_keys( $extra_qty ) as $extra_id ) {
			if ( ! Extras::find( $extra_id ) ) {
				return new \WP_Error( 'drivebook_invalid_extra', __( 'Extra not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}
		}

		$price_type_id = absint( (string) $request->get_param( 'price_type' ) );

		if ( $price_type_id > 0 && ! \DriveBook\Services\PriceTypes::find( $price_type_id ) ) {
			return new \WP_Error( 'drivebook_invalid_price_type', __( 'Price type not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$quote = Pricing::quote( $vehicle->ID, $pickup, $return, $pickup_location, $return_location, $extra_qty, $price_type_id, (string) $request->get_param( 'coupon' ) );

		if ( '' !== $quote['coupon_error'] ) {
			return new \WP_Error( 'drivebook_invalid_coupon', $quote['coupon_error'], [ 'status' => 400 ] );
		}

		$post_id = Bookings::create(
			[
				'customer_name'   => $name,
				'customer_email'  => $email,
				'customer_phone'  => $details['phone'] ?? '',
				'customer_nif'    => $details['nif'] ?? '',
				'customer_details' => array_diff_key( $details, [ 'phone' => 1, 'nif' => 1, 'terms_accepted' => 1 ] ),
				'terms_accepted'  => $details['terms_accepted'] ?? '',
				'vehicle_id'      => $vehicle->ID,
				'pickup'          => $pickup->format( 'Y-m-d H:i:s' ),
				'return'          => $return->format( 'Y-m-d H:i:s' ),
				'pickup_location' => $pickup_location,
				'return_location' => $return_location,
				'quote'           => $quote,
				'extras'          => $quote['extras'],
				'tax'             => $quote['tax'],
				'price_type'      => $quote['price_type'],
				'deposit'         => $quote['deposit'],
				'status'          => 'pending',
				'notes'           => sanitize_textarea_field( (string) $request->get_param( 'notes' ) ),
				'flight'          => \DriveBook\Services\Bookings::flight( (string) $request->get_param( 'flight' ) ),
				'pickup_address'  => $addresses['pickup'],
				'return_address'  => $addresses['return'],
				// The visitor's browser language; anything but Portuguese gets English.
				'language'        => (string) ( $request->get_param( 'language' ) ?? get_locale() ),
				'total'           => (float) $quote['total'],
				'notify'          => true,
				'source'          => 'public',
				'partner_id'      => ( static function ( string $code ): int {
					$partner = '' !== $code && \DriveBook\Features::has( 'partners' ) ? Partners::find_by_code( $code ) : null;

					return $partner ? $partner['id'] : 0;
				} )( null === $request->get_param( 'partner_code' ) ? ( \DriveBook\Features::has( 'partners' ) ? \DriveBook\Frontend\Referral::current() : '' ) : (string) $request->get_param( 'partner_code' ) ),
			]
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		return rest_ensure_response(
			[
				'id'     => $post_id,
				'status' => 'pending',
				'total'  => (float) $quote['total'],
			] + self::checkout( $post_id, (float) $quote['total'], (string) $request->get_param( 'return_url' ) )
		);
	}

	/**
	 * Online payment step: the Stripe page the customer is sent to. A Stripe
	 * failure never loses the booking; it is simply left to be paid later.
	 */
	private static function checkout( int $booking_id, float $total, string $return_url = '' ): array {
		if ( ! \DriveBook\Features::has( 'payments' ) || ! \DriveBook\Services\Payments::online_enabled() || $total <= 0 ) {
			return [];
		}

		// Payments only exists with the add-on: the return address is checked here, after has( 'payments' ).
		// A Pro add-on older than 0.2.30 has no allowed sites: back to the booking page, never an error
		$back    = method_exists( \DriveBook\Services\Payments::class, 'allowed_return_url' ) ? \DriveBook\Services\Payments::allowed_return_url( $return_url ) : '';
		$session = \DriveBook\Services\Payments::checkout( $booking_id, \DriveBook\Services\Payments::online_amount( $total ), $back );

		return is_wp_error( $session )
			? [ 'payment_error' => true ]
			: [ 'checkout_url' => $session['url'], 'pay_amount' => $session['amount'] ];
	}

	/**
	 * Customer fields the booking form is set to ask for (Settings::booking_form):
	 * required ones must be filled, dates must be real dates, the rest is ignored.
	 *
	 * @return array<string, string>|\WP_Error Field => value, plus terms_accepted (a datetime) when asked.
	 */
	private static function customer_details( array $customer, bool $terms_accepted ): array|\WP_Error {
		$form    = \DriveBook\Settings::booking_form();
		$defs    = \DriveBook\Settings::booking_form_fields();
		$details = [];

		foreach ( $form['fields'] as $key => $mode ) {
			if ( 'off' === $mode ) {
				continue;
			}

			$value = substr( sanitize_text_field( (string) ( $customer[ $key ] ?? '' ) ), 0, 120 );

			if ( '' !== $value && 'date' === $defs[ $key ]['type'] ) {
				$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
				$value = $date && $date->format( 'Y-m-d' ) === $value ? $value : '';

				if ( '' === $value ) {
					/* translators: %s: field name, e.g. "Date of birth". */
					return new \WP_Error( 'drivebook_invalid_field', sprintf( __( 'Please enter a valid date in: %s', 'crisconnect-car-rental-booking' ), $defs[ $key ]['label'] ), [ 'status' => 400 ] );
				}
			}

			if ( 'required' === $mode && '' === $value ) {
				/* translators: %s: field name, e.g. "Driving licence number". */
				return new \WP_Error( 'drivebook_missing_field', sprintf( __( 'Please fill in: %s', 'crisconnect-car-rental-booking' ), $defs[ $key ]['label'] ), [ 'status' => 400 ] );
			}

			$details[ $key ] = $value;
		}

		if ( $form['terms'] ) {
			if ( ! $terms_accepted ) {
				return new \WP_Error( 'drivebook_terms', __( 'Please accept the terms and conditions.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}
			$details['terms_accepted'] = current_time( 'mysql' );
		}

		return $details;
	}

	/** Hash of the booking website key (Settings → Booking form). */
	public const SITE_KEY_OPTION = 'drivebook_site_key';

	public static function new_site_key(): string {
		$key = 'dbs_' . bin2hex( random_bytes( 20 ) );
		update_option( self::SITE_KEY_OPTION, hash( 'sha256', $key ), false );

		return $key;
	}

	/** Whether the request carries the booking website key (header X-DriveBook-Site-Key). */
	private static function from_booking_site(): bool {
		$hash = (string) get_option( self::SITE_KEY_OPTION, '' );
		$key  = isset( $_SERVER['HTTP_X_DRIVEBOOK_SITE_KEY'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_DRIVEBOOK_SITE_KEY'] ) ) : '';

		return '' !== $hash && '' !== $key && hash_equals( $hash, hash( 'sha256', $key ) );
	}

	private static function within_rate_limit(): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		// The booking website limits its own visitors; all its bookings come from one server.
		if ( '' === $ip || self::from_booking_site() ) {
			return true;
		}

		/**
		 * Filters how many public booking requests one IP may make per hour.
		 *
		 * @param int $limit Requests per hour. Default 5.
		 */
		$limit = (int) apply_filters( 'drivebook_public_rate_limit', 5 );
		$key   = 'drivebook_rl_' . md5( $ip );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		return true;
	}

	private static function parse_date( string $value ): ?\DateTimeImmutable {
		try {
			return new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception ) {
			return null;
		}
	}
}
