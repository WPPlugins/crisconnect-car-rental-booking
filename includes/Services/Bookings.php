<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Booking persistence shared by the admin app and the public form.
 * Expects data already sanitized/validated by the caller.
 */
final class Bookings {

	/**
	 * @param array $data Sanitized booking data (customer_*, vehicle_id,
	 *                    pickup, return, status, notes, total, notify?).
	 */
	public static function create( array $data ): int|\WP_Error {
		$post_id = wp_insert_post(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_title'  => $data['customer_name'],
				'post_status' => 'publish',
			],
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::persist( $post_id, $data );
		update_post_meta( $post_id, Booking::META_SOURCE, in_array( $data['source'] ?? '', [ 'public', 'partner' ], true ) ? $data['source'] : 'admin' );

		/**
		 * Fires after a booking is created (admin app or public form).
		 *
		 * @param int   $post_id Booking post ID.
		 * @param array $data Sanitized booking data.
		 */
		do_action( 'drivebook_booking_created', $post_id, $data );

		return $post_id;
	}

	/** Arrival flight number as airlines print it ("TP 1689" → "TP1689"); empty when not given. */
	public static function flight( string $value ): string {
		return substr( strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $value ) ), 0, 10 );
	}

	public static function persist( int $post_id, array $data ): void {
		$country                = (string) ( $data['customer_fields']['country'] ?? $data['customer_details']['country'] ?? Customers::find( (int) get_post_meta( $post_id, Booking::META_CUSTOMER_ID, true ) )['country'] ?? '' );
		$data['customer_phone'] = Customers::phone( (string) ( $data['customer_phone'] ?? '' ), $country );
		update_post_meta( $post_id, Booking::META_VEHICLE, $data['vehicle_id'] );
		update_post_meta( $post_id, Booking::META_PICKUP, $data['pickup'] );
		update_post_meta( $post_id, Booking::META_RETURN, $data['return'] );
		update_post_meta( $post_id, Booking::META_PICKUP_LOCATION, (int) ( $data['pickup_location'] ?? 0 ) );
		update_post_meta( $post_id, Booking::META_RETURN_LOCATION, (int) ( $data['return_location'] ?? 0 ) );
		update_post_meta( $post_id, Booking::META_STATUS, $data['status'] );
		update_post_meta( $post_id, Booking::META_CUSTOMER_NAME, $data['customer_name'] );
		update_post_meta( $post_id, Booking::META_CUSTOMER_EMAIL, $data['customer_email'] );
		update_post_meta( $post_id, Booking::META_CUSTOMER_PHONE, $data['customer_phone'] );
		update_post_meta( $post_id, Booking::META_CUSTOMER_NIF, (string) ( $data['customer_nif'] ?? '' ) );

		$customer_id = Customers::upsert(
			[
				'name'  => $data['customer_name'],
				'email' => $data['customer_email'],
				'phone' => $data['customer_phone'],
				'nif'   => (string) ( $data['customer_nif'] ?? '' ),
			],
			(int) get_post_meta( $post_id, Booking::META_CUSTOMER_ID, true )
		);
		update_post_meta( $post_id, Booking::META_CUSTOMER_ID, $customer_id );
		if ( ! empty( $data['customer_details'] ) ) {
			Customers::fill_blanks( $customer_id, (array) $data['customer_details'] );
		}
		if ( ! empty( $data['customer_fields'] ) ) {
			Customers::set_fields( $customer_id, (array) $data['customer_fields'] );
		}
		if ( ! empty( $data['terms_accepted'] ) ) {
			update_post_meta( $post_id, Booking::META_TERMS_ACCEPTED, (string) $data['terms_accepted'] );
		}
		update_post_meta( $post_id, Booking::META_TOTAL, $data['total'] );
		update_post_meta( $post_id, Booking::META_NOTES, $data['notes'] );

		// Optional: callers that never send it (older integrations) keep what is stored.
		if ( array_key_exists( 'flight', $data ) ) {
			update_post_meta( $post_id, Booking::META_FLIGHT, self::flight( (string) $data['flight'] ) );
		}
		foreach ( [ 'pickup_address' => Booking::META_PICKUP_ADDRESS, 'return_address' => Booking::META_RETURN_ADDRESS ] as $key => $meta_key ) {
			if ( array_key_exists( $key, $data ) ) {
				update_post_meta( $post_id, $meta_key, sanitize_text_field( (string) $data[ $key ] ) );
			}
		}
		if ( array_key_exists( 'language', $data ) ) {
			update_post_meta( $post_id, Booking::META_LANGUAGE, \DriveBook\I18n::language( (string) $data['language'] ) );
		}
		update_post_meta( $post_id, Booking::META_EXTRAS, is_array( $data['extras'] ?? null ) ? $data['extras'] : [] );

		if ( is_array( $data['tax'] ?? null ) ) {
			update_post_meta( $post_id, Booking::META_TAX, $data['tax'] );
		} else {
			delete_post_meta( $post_id, Booking::META_TAX );
		}

		if ( is_array( $data['price_type'] ?? null ) ) {
			update_post_meta( $post_id, Booking::META_PRICE_TYPE, $data['price_type'] );
		} else {
			delete_post_meta( $post_id, Booking::META_PRICE_TYPE );
		}

		update_post_meta( $post_id, Booking::META_DEPOSIT, (float) ( $data['deposit'] ?? 0 ) );

		if ( is_array( $data['quote'] ?? null ) ) {
			$previous = (array) get_post_meta( $post_id, Booking::META_QUOTE, true );
			if ( \DriveBook\Features::has( 'coupons' ) ) {
				Coupons::track( (int) ( $previous['coupon']['id'] ?? 0 ), (int) ( $data['quote']['coupon']['id'] ?? 0 ) );
			}
			update_post_meta( $post_id, Booking::META_QUOTE, $data['quote'] );
		}

		// Partner: explicit choice wins; otherwise keep the current partner and
		// recompute the commission against the (possibly new) total.
		$partner_id = array_key_exists( 'partner_id', $data )
			? (int) $data['partner_id']
			: (int) get_post_meta( $post_id, Booking::META_PARTNER, true );

		// A partner's discount code: the booking goes to that partner unless one was chosen.
		$coupon = ! empty( $data['quote']['coupon']['id'] ) && \DriveBook\Features::has( 'coupons' ) ? Coupons::find( (int) $data['quote']['coupon']['id'] ) : null;
		if ( $partner_id <= 0 && ( $coupon['partner_id'] ?? 0 ) > 0 ) {
			$partner_id         = (int) $coupon['partner_id'];
			$data['partner_id'] = $partner_id;
		}

		if ( \DriveBook\Features::has( 'partners' ) && ( $partner_id > 0 || array_key_exists( 'partner_id', $data ) ) ) {
			Partners::attach( $post_id, $partner_id );
		}
	}
}
