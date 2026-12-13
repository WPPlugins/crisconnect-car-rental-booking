<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Pickup/return locations (custom table). The one-way fee of the RETURN
 * location is charged when it differs from the pickup location; Pro can
 * replace this with a pair matrix via the drivebook_one_way_fee filter.
 */
final class Locations {

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_locations';
	}

	/**
	 * @return array<int, array{id: int, name: string, address: string, one_way_fee: float, latitude: ?float, longitude: ?float, description: string, dropoffs: int[]}>
	 */
	public static function all(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY name ASC", $table ), ARRAY_A );

		return array_map( [ self::class, 'shape' ], $rows ?: [] );
	}

	public static function find( int $id ): ?array {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ),
			ARRAY_A
		);

		return $row ? self::shape( $row ) : null;
	}

	/**
	 * @param array{name: string, address: string, one_way_fee: float, latitude: ?float, longitude: ?float, description: string, dropoffs: int[]} $data
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			array_merge( self::row( $data ), [ 'created_at' => current_time( 'mysql' ) ] )
		);

		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, array $data ): bool {
		global $wpdb;

		return false !== $wpdb->update( self::table(), self::row( $data ), [ 'id' => $id ], null, [ '%d' ] );
	}

	/**
	 * Whether a return location is allowed for a pickup location.
	 * A location with no drop-off combinations allows every destination.
	 */
	public static function dropoff_allowed( int $pickup_id, int $return_id ): bool {
		if ( $pickup_id <= 0 || $return_id <= 0 ) {
			return true;
		}

		$pickup = self::find( $pickup_id );

		if ( ! $pickup || [] === $pickup['dropoffs'] ) {
			return true;
		}

		return in_array( $return_id, $pickup['dropoffs'], true );
	}

	private static function row( array $data ): array {
		return [
			'name'        => (string) $data['name'],
			'address'     => (string) ( $data['address'] ?? '' ),
			'one_way_fee' => max( 0, (float) ( $data['one_way_fee'] ?? 0 ) ),
			'latitude'    => isset( $data['latitude'] ) && null !== $data['latitude'] ? (float) $data['latitude'] : null,
			'longitude'   => isset( $data['longitude'] ) && null !== $data['longitude'] ? (float) $data['longitude'] : null,
			'description' => (string) ( $data['description'] ?? '' ),
			'dropoffs'    => implode( ',', array_map( 'absint', (array) ( $data['dropoffs'] ?? [] ) ) ),
			'address_required' => empty( $data['address_required'] ) ? 0 : 1,
		];
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	/** Fees between two locations, set in the admin: [{from, to, amount, both_ways}]. */
	public const PAIR_FEES_OPTION = 'drivebook_location_fees';

	public static function pair_fees(): array {
		return array_values( (array) get_option( self::PAIR_FEES_OPTION, [] ) );
	}

	/** Keeps valid rows only (known locations, amount ≥ 0), one per pair, and saves them. */
	public static function save_pair_fees( array $rows ): array {
		$clean = [];
		foreach ( $rows as $row ) {
			$from = absint( $row['from'] ?? 0 );
			$to   = absint( $row['to'] ?? 0 );
			if ( ! $from || ! $to || ! self::find( $from ) || ! self::find( $to ) ) {
				continue;
			}
			$clean[ "$from-$to" ] = [
				'from'      => $from,
				'to'        => $to,
				'amount'    => round( max( 0, (float) ( $row['amount'] ?? 0 ) ), 2 ),
				'both_ways' => ! empty( $row['both_ways'] ),
			];
		}
		update_option( self::PAIR_FEES_OPTION, array_values( $clean ), false );

		return array_values( $clean );
	}

	/** Out-of-hours fee: {enabled, from, to ("HH:MM"), pickup, return, max, vehicles[], locations[]}; empty lists = all. */
	public const OUT_OF_HOURS_OPTION = 'drivebook_out_of_hours';

	public static function out_of_hours(): array {
		return wp_parse_args( (array) get_option( self::OUT_OF_HOURS_OPTION, [] ), [ 'enabled' => false, 'from' => '22:00', 'to' => '07:00', 'pickup' => 0.0, 'return' => 0.0, 'max' => 0.0, 'vehicles' => [], 'locations' => [] ] );
	}

	public static function save_out_of_hours( array $data ): array {
		$time  = static fn( $v, string $d ): string => is_string( $v ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : $d;
		$money = static fn( $v ): float => round( max( 0, (float) $v ), 2 );
		$ids   = static fn( $v ): array => array_values( array_unique( array_filter( array_map( 'absint', (array) $v ) ) ) );
		$clean = [
			'enabled'   => ! empty( $data['enabled'] ),
			'from'      => $time( $data['from'] ?? '', '22:00' ),
			'to'        => $time( $data['to'] ?? '', '07:00' ),
			'pickup'    => $money( $data['pickup'] ?? 0 ),
			'return'    => $money( $data['return'] ?? 0 ),
			'max'       => $money( $data['max'] ?? 0 ),
			'vehicles'  => $ids( $data['vehicles'] ?? [] ),
			'locations' => $ids( $data['locations'] ?? [] ),
		];
		update_option( self::OUT_OF_HOURS_OPTION, $clean, false );

		return $clean;
	}

	/** Special-dates fee: {enabled, dates[] ("MM-DD", every year), pickup, return, max, vehicles[], locations[]}; empty lists = all. */
	public const DATE_FEE_OPTION = 'drivebook_date_fee';

	public static function date_fee(): array {
		return wp_parse_args( (array) get_option( self::DATE_FEE_OPTION, [] ), [ 'enabled' => false, 'dates' => [], 'pickup' => 0.0, 'return' => 0.0, 'max' => 0.0, 'vehicles' => [], 'locations' => [] ] );
	}

	public static function save_date_fee( array $data ): array {
		$money = static fn( $v ): float => round( max( 0, (float) $v ), 2 );
		$ids   = static fn( $v ): array => array_values( array_unique( array_filter( array_map( 'absint', (array) $v ) ) ) );
		$dates = array_filter(
			array_map( static fn( $d ): string => is_string( $d ) ? trim( $d ) : '', (array) ( $data['dates'] ?? [] ) ),
			static fn( string $d ): bool => (bool) preg_match( '/^(\d\d)-(\d\d)$/', $d, $m ) && checkdate( (int) $m[1], (int) $m[2], 2024 )
		);
		sort( $dates );
		$clean = [
			'enabled'   => ! empty( $data['enabled'] ),
			'dates'     => array_values( array_unique( $dates ) ),
			'pickup'    => $money( $data['pickup'] ?? 0 ),
			'return'    => $money( $data['return'] ?? 0 ),
			'max'       => $money( $data['max'] ?? 0 ),
			'vehicles'  => $ids( $data['vehicles'] ?? [] ),
			'locations' => $ids( $data['locations'] ?? [] ),
		];
		update_option( self::DATE_FEE_OPTION, $clean, false );

		return $clean;
	}

	/** Fee for a pickup and/or return on one of the special dates (e.g. 24/12, 31/12), capped at max. */
	public static function date_fee_for( int $vehicle_id, int $pickup_id, int $return_id, \DateTimeImmutable $pickup, \DateTimeImmutable $return ): float {
		$o = self::date_fee();
		if ( ! $o['enabled'] || ! $o['dates'] || ( $o['vehicles'] && ! in_array( $vehicle_id, $o['vehicles'], true ) ) ) {
			return 0.0;
		}

		$on   = static fn( \DateTimeImmutable $d ): bool => in_array( $d->format( 'm-d' ), $o['dates'], true );
		$here = static fn( int $loc ): bool => ! $o['locations'] || in_array( $loc, $o['locations'], true );
		$fee  = ( $on( $pickup ) && $here( $pickup_id ) ? $o['pickup'] : 0.0 ) + ( $on( $return ) && $here( $return_id ) ? $o['return'] : 0.0 );
		if ( $o['max'] > 0 ) {
			$fee = min( $fee, $o['max'] );
		}

		return round( $fee, 2 );
	}

	/** Location fee promotion: {enabled, amount, min_days, until (Y-m-d, booking date), locations[], partners[]}. */
	public const FEE_PROMO_OPTION = 'drivebook_fee_promo';

	public static function fee_promo(): array {
		return wp_parse_args( (array) get_option( self::FEE_PROMO_OPTION, [] ), [ 'enabled' => false, 'amount' => 0.0, 'min_days' => 0, 'until' => '', 'locations' => [], 'partners' => [] ] );
	}

	public static function save_fee_promo( array $data ): array {
		$ids   = static fn( $v ): array => array_values( array_unique( array_filter( array_map( 'absint', (array) $v ) ) ) );
		$until = (string) ( $data['until'] ?? '' );
		$clean = [
			'enabled'   => ! empty( $data['enabled'] ),
			'amount'    => round( max( 0, (float) ( $data['amount'] ?? 0 ) ), 2 ),
			'min_days'  => absint( $data['min_days'] ?? 0 ),
			'until'     => preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $until, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $until : '',
			'locations' => $ids( $data['locations'] ?? [] ),
			'partners'  => $ids( $data['partners'] ?? [] ),
		];
		update_option( self::FEE_PROMO_OPTION, $clean, false );

		return $clean;
	}

	/**
	 * Promotional location fee, or null when the promotion does not apply: pickup AND
	 * return at one of its locations, at least min_days, booked on or before "until",
	 * and through one of its partners (no partners listed = every channel). Never raises the fee.
	 */
	public static function fee_promo_for( int $pickup_id, int $return_id, int $days, int $partner_id, float $fee ): ?float {
		$o = self::fee_promo();
		if ( ! $o['enabled'] || ! $o['locations'] || $days < $o['min_days'] || ( '' !== $o['until'] && current_time( 'Y-m-d' ) > $o['until'] )
			|| ! in_array( $pickup_id, $o['locations'], true ) || ! in_array( $return_id, $o['locations'], true )
			|| ( $o['partners'] && ! in_array( $partner_id, $o['partners'], true ) ) ) {
			return null;
		}

		return min( $fee, (float) $o['amount'] );
	}

	/**
	 * Fee for a pickup and/or return inside the out-of-hours window (both ends
	 * included; a window like 22:00–07:00 crosses midnight), capped at max.
	 */
	public static function out_of_hours_fee( int $vehicle_id, int $pickup_id, int $return_id, \DateTimeImmutable $pickup, \DateTimeImmutable $return ): float {
		$o = self::out_of_hours();
		if ( ! $o['enabled'] || ( $o['vehicles'] && ! in_array( $vehicle_id, $o['vehicles'], true ) ) ) {
			return 0.0;
		}

		$from = $o['from'];
		$to   = $o['to'];
		$in   = static function ( \DateTimeImmutable $d ) use ( $from, $to ): bool {
			$t = $d->format( 'H:i' );
			return $from <= $to ? ( $t >= $from && $t <= $to ) : ( $t >= $from || $t <= $to );
		};
		$here = static fn( int $loc ): bool => ! $o['locations'] || in_array( $loc, $o['locations'], true );

		$fee = ( $in( $pickup ) && $here( $pickup_id ) ? $o['pickup'] : 0.0 ) + ( $in( $return ) && $here( $return_id ) ? $o['return'] : 0.0 );
		if ( $o['max'] > 0 ) {
			$fee = min( $fee, $o['max'] );
		}

		return round( $fee, 2 );
	}

	public static function one_way_fee( int $pickup_id, int $return_id ): float {
		$fee = 0.0;

		// A fee set for this pair (also pickup and return at the same place) wins over the return location's fee.
		$pair = null;
		foreach ( self::pair_fees() as $row ) {
			if ( ( $row['from'] === $pickup_id && $row['to'] === $return_id ) || ( $row['both_ways'] && $row['from'] === $return_id && $row['to'] === $pickup_id ) ) {
				$pair = (float) $row['amount'];
				break;
			}
		}

		if ( null !== $pair ) {
			$fee = $pair;
		} elseif ( $pickup_id > 0 && $return_id > 0 && $pickup_id !== $return_id ) {
			$return_location = self::find( $return_id );
			$fee             = $return_location ? $return_location['one_way_fee'] : 0.0;
		}

		/**
		 * Filters the one-way fee for a pickup → return location pair.
		 *
		 * @param float $fee Fee amount.
		 * @param int   $pickup_id Pickup location ID.
		 * @param int   $return_id Return location ID.
		 */
		return (float) apply_filters( 'drivebook_one_way_fee', $fee, $pickup_id, $return_id );
	}

	private static function shape( array $row ): array {
		return [
			'id'          => (int) $row['id'],
			'name'        => (string) $row['name'],
			'address'     => (string) ( $row['address'] ?? '' ),
			'one_way_fee' => (float) $row['one_way_fee'],
			'latitude'    => isset( $row['latitude'] ) && null !== $row['latitude'] ? (float) $row['latitude'] : null,
			'longitude'   => isset( $row['longitude'] ) && null !== $row['longitude'] ? (float) $row['longitude'] : null,
			'description' => (string) ( $row['description'] ?? '' ),
			'dropoffs'    => array_values( array_filter( array_map( 'absint', explode( ',', (string) ( $row['dropoffs'] ?? '' ) ) ) ) ),
			// No counter here: the car is taken to the customer's hotel or address, so the booking asks for it.
			'address_required' => ! empty( $row['address_required'] ),
		];
	}
}
