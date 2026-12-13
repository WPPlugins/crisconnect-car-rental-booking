<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Pricing engine. Free tier: flat daily rate × rental days.
 * Pro hooks into the filters for seasons, duration discounts, extras.
 */
final class Pricing {

	public const META_DAILY_RATE = '_drivebook_daily_rate';
	public const META_DEPOSIT    = '_drivebook_deposit';
	public const META_RATE_TIERS = '_drivebook_rate_tiers';

	/** Daily rate for a rental of $days: the vehicle's rate, or its rate "from N days" (e.g. 4:45, 8:40). */
	/** The lowest price a day can have for this vehicle: price by duration and duration discount, 1 to 30 days (no seasons). */
	public static function lowest_daily_rate( int $vehicle_id ): float {
		$lowest = self::daily_rate( $vehicle_id, 1 );
		for ( $days = 2; $days <= 30; $days++ ) {
			$discount = Discounts::best_for( $days );
			$lowest   = min( $lowest, self::daily_rate( $vehicle_id, $days ) * ( 1 - ( $discount ? $discount['percent'] / 100 : 0 ) ) );
		}

		return round( $lowest, 2 );
	}

	public static function daily_rate( int $vehicle_id, int $days ): float {
		$rate = (float) get_post_meta( $vehicle_id, self::META_DAILY_RATE, true );

		foreach ( self::tiers( (string) get_post_meta( $vehicle_id, self::META_RATE_TIERS, true ) ) as $min_days => $tier_rate ) {
			if ( $days >= $min_days ) {
				$rate = $tier_rate;
			}
		}

		return $rate;
	}

	/**
	 * Parses "4:45, 8:40" (from N days: rate per day) into [4 => 45.0, 8 => 40.0],
	 * sorted by days. Accepts a decimal comma ("4:45,50"). Invalid parts are dropped.
	 *
	 * @return array<int, float>
	 */
	public static function tiers( string $raw ): array {
		$tiers = [];

		foreach ( preg_split( '/[;\s]+|,(?=\s*\d+\s*:)/', trim( $raw ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $part ) {
			if ( preg_match( '/^(\d+):(\d+(?:[.,]\d{1,2})?)$/', $part, $m ) && (int) $m[1] >= 2 ) {
				$tiers[ (int) $m[1] ] = (float) str_replace( ',', '.', $m[2] );
			}
		}

		ksort( $tiers );

		return $tiers;
	}

	/**
	 * Rental days are 24h periods, industry-standard: any started
	 * period counts as a full day. Minimum one day.
	 */
	public static function rental_days( \DateTimeImmutable $pickup, \DateTimeImmutable $return ): int {
		$seconds = max( 0, $return->getTimestamp() - $pickup->getTimestamp() );
		$days    = max( 1, (int) ceil( $seconds / DAY_IN_SECONDS ) );

		/**
		 * Filters the number of billable rental days for a period.
		 *
		 * @param int                $days Billable days.
		 * @param \DateTimeImmutable $pickup Pickup date/time.
		 * @param \DateTimeImmutable $return Return date/time.
		 */
		return (int) apply_filters( 'drivebook_rental_days', $days, $pickup, $return );
	}

	/**
	 * @param int[] $extras Extra IDs to include.
	 * Full pipeline: rental (day-by-day seasonal rates) → duration
	 * discount → price type (fare) → + one-way fee + extras → tax.
	 * Deposit is informational only, never added to the total.
	 *
	 * @param int[] $extras Extra IDs to include.
	 */
	public static function quote(
		int $vehicle_id,
		\DateTimeImmutable $pickup,
		\DateTimeImmutable $return,
		int $pickup_location = 0,
		int $return_location = 0,
		array $extras = [],
		int $price_type_id = 0,
		string $coupon_code = '',
		int $keep_coupon_id = 0
	): array {
		$days = self::rental_days( $pickup, $return );
		$rate = self::daily_rate( $vehicle_id, $days );

		// Seasonal pricing, day by day.
		$rental = 0.0;
		$cursor = $pickup;
		for ( $i = 0; $i < $days; $i++ ) {
			$rental += $rate * ( 1 + Seasons::adjustment_for( $cursor->format( 'Y-m-d' ), $vehicle_id ) / 100 );
			$cursor  = $cursor->modify( '+1 day' );
		}
		$rental = round( $rental, 2 );

		// Duration discount on the rental amount.
		$discount        = Discounts::best_for( $days );
		$discount_amount = $discount ? round( $rental * $discount['percent'] / 100, 2 ) : 0.0;
		$rental_after    = round( $rental - $discount_amount, 2 );

		// Price type (fare): explicit choice, or the default one.
		$price_type = $price_type_id > 0 ? PriceTypes::find( $price_type_id ) : PriceTypes::default_type();
		$fare_total = 0.0;

		if ( $price_type ) {
			$fare_total = 'per_day' === $price_type['mode']
				? round( $price_type['amount'] * $days, 2 )
				: round( $rental_after * $price_type['amount'] / 100, 2 );
		}

		$fee    = Locations::one_way_fee( $pickup_location, $return_location );
		// Channel of the request: the partner behind a partner-API call, 0 for the own site and the admin.
		$channel = class_exists( \DriveBook\Api\PartnersController::class ) ? (int) \DriveBook\Api\PartnersController::api_partner() : 0;
		$promo   = Locations::fee_promo_for( $pickup_location, $return_location, $days, $channel, $fee );
		$fee     = $promo ?? $fee;
		// Out-of-hours fee goes with the location fee: one line on invoices, emails and contracts.
		$ooh    = Locations::out_of_hours_fee( $vehicle_id, $pickup_location, $return_location, $pickup, $return );
		$dfee   = Locations::date_fee_for( $vehicle_id, $pickup_location, $return_location, $pickup, $return );
		$fee   += $ooh + $dfee;
		// Only the extras this vehicle can have, plus the mandatory ones (regional tax, cleaning…).
		$allowed = array_column( Extras::applicable( $vehicle_id ), 'id' );
		$extras  = array_intersect_key( Extras::quantities( $extras ), array_flip( $allowed ) );
		foreach ( Extras::mandatory_for( $vehicle_id ) as $id ) {
			$extras[ $id ] ??= 1;
		}
		$priced  = Extras::compute( $extras, $days );

		$subtotal = round( $rental_after + $fare_total + $fee + $priced['total'], 2 );

		// Coupon, before tax: off the whole booking, or off the rental only when the coupon says so.
		$coupon       = null;
		$coupon_error = '';

		if ( '' !== trim( $coupon_code ) && \DriveBook\Features::has( 'coupons' ) ) {
			$valid = Coupons::validate( $coupon_code, $days, $keep_coupon_id );

			if ( is_wp_error( $valid ) ) {
				$coupon_error = $valid->get_error_message();
			} else {
				$coupon = [
					'id'     => $valid['id'],
					'code'   => $valid['code'],
					'type'   => $valid['type'],
					'value'  => $valid['value'],
					'applies_to' => $valid['applies_to'],
					'amount'     => Coupons::discount( $valid, 'rental' === $valid['applies_to'] ? $rental_after : $subtotal ),
				];
				$subtotal = round( $subtotal - $coupon['amount'], 2 );
			}
		}
		$tax      = Taxes::apply( $subtotal );
		$total    = $tax && ! $tax['included'] ? round( $subtotal + $tax['amount'], 2 ) : $subtotal;

		$quote = [
			'days'         => $days,
			'daily_rate'   => $rate,
			'rental'       => $rental,
			'discount'     => $discount
				? [
					'min_days' => $discount['min_days'],
					'percent'  => $discount['percent'],
					'amount'   => $discount_amount,
				]
				: null,
			'price_type'   => $price_type
				? [
					'id'     => $price_type['id'],
					'name'   => $price_type['name'],
					'mode'   => $price_type['mode'],
					'amount' => $price_type['amount'],
					'total'  => $fare_total,
				]
				: null,
			'one_way_fee'  => round( $fee, 2 ),
			'out_of_hours' => $ooh, // already inside one_way_fee
			'date_fee'     => $dfee, // already inside one_way_fee
			'extras'       => $priced['items'],
			'extras_total' => $priced['total'],
			'coupon'       => $coupon,
			'coupon_error' => $coupon_error,
			'subtotal'     => $subtotal,
			'tax'          => $tax,
			'total'        => $total,
			'deposit'      => (float) get_post_meta( $vehicle_id, self::META_DEPOSIT, true ),
			'currency'     => \DriveBook\Settings::currency(),
		];

		/**
		 * Filters a rental quote before it is returned.
		 *
		 * Pro hooks here for seasonal rates, duration discounts and fees.
		 *
		 * @param array              $quote {days, daily_rate, total, currency}.
		 * @param int                $vehicle_id Vehicle post ID.
		 * @param \DateTimeImmutable $pickup Pickup date/time.
		 * @param \DateTimeImmutable $return Return date/time.
		 */
		return (array) apply_filters( 'drivebook_quote', $quote, $vehicle_id, $pickup, $return );
	}
}
