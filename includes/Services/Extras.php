<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Bookable extras (GPS, child seat…). Price is either per rental day
 * or fixed per booking. Bookings store a snapshot of the chosen extras
 * so historical totals survive later price changes.
 */
final class Extras {

	public const PRICE_TYPES = [ 'per_day', 'fixed' ];

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_extras';
	}

	/**
	 * @return array<int, array{id: int, name: string, price: float, price_type: string}>
	 */
	public static function all(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, price, price_type, tax_rate, is_fee, max_price, mandatory, vehicles, image_id, multiple FROM %i ORDER BY name ASC", $table ), ARRAY_A );

		return array_map( [ self::class, 'shape' ], $rows ?: [] );
	}

	public static function find( int $id ): ?array {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, name, price, price_type, tax_rate, is_fee, max_price, mandatory, vehicles, image_id, multiple FROM %i WHERE id = %d", $table, $id ),
			ARRAY_A
		);

		return $row ? self::shape( $row ) : null;
	}

	/**
	 * @param array{tax_rate?: ?float, is_fee?: bool, max_price?: ?float} $more VAT rate of this extra (null = the booking's rate)
	 *                                                      and whether it is a fee (e.g. regional tax), kept out of partner commissions.
	 */
	public static function create( string $name, float $price, string $price_type, array $more = [] ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			[
				'name'       => $name,
				'price'      => max( 0, $price ),
				'price_type' => in_array( $price_type, self::PRICE_TYPES, true ) ? $price_type : 'per_day',
				'created_at' => current_time( 'mysql' ),
			] + self::more( $more )
		);

		return (int) $wpdb->insert_id;
	}

	/** Only the keys given in $more change: the Vik sync updates name and price without touching VAT or the fee flag. */
	public static function update( int $id, string $name, float $price, string $price_type, array $more = [] ): bool {
		global $wpdb;

		return false !== $wpdb->update(
			self::table(),
			[
				'name'       => $name,
				'price'      => max( 0, $price ),
				'price_type' => in_array( $price_type, self::PRICE_TYPES, true ) ? $price_type : 'per_day',
			] + self::more( $more ),
			[ 'id' => $id ]
		);
	}

	private static function more( array $more ): array {
		$out = [];
		if ( array_key_exists( 'tax_rate', $more ) ) {
			$out['tax_rate'] = null === $more['tax_rate'] || '' === $more['tax_rate'] ? null : max( 0, min( 100, (float) $more['tax_rate'] ) );
		}
		if ( array_key_exists( 'is_fee', $more ) ) {
			$out['is_fee'] = $more['is_fee'] ? 1 : 0;
		}
		if ( array_key_exists( 'max_price', $more ) ) {
			$out['max_price'] = null === $more['max_price'] || '' === $more['max_price'] || (float) $more['max_price'] <= 0 ? null : (float) $more['max_price'];
		}
		if ( array_key_exists( 'mandatory', $more ) ) {
			$out['mandatory'] = $more['mandatory'] ? 1 : 0;
		}
		if ( array_key_exists( 'multiple', $more ) ) {
			$out['multiple'] = $more['multiple'] ? 1 : 0;
		}
		if ( array_key_exists( 'image_id', $more ) ) {
			$id              = absint( $more['image_id'] );
			$out['image_id'] = $id && str_starts_with( (string) get_post_mime_type( $id ), 'image/' ) ? $id : null;
		}
		if ( array_key_exists( 'vehicles', $more ) ) {
			$ids             = array_values( array_unique( array_filter( array_map( 'absint', (array) $more['vehicles'] ) ) ) );
			$out['vehicles'] = $ids ? implode( ',', $ids ) : null;
		}
		return $out;
	}

	/**
	 * Extras as id => quantity. Accepts a list of IDs (one of each) or a map of
	 * ID => quantity (e.g. two child seats); quantities from 1 to 9.
	 *
	 * @return array<int, int>
	 */
	public static function quantities( array $extras ): array {
		$out = [];
		foreach ( $extras as $key => $value ) {
			[ $id, $qty ] = array_values( $extras ) === $extras ? [ absint( $value ), 1 ] : [ absint( $key ), absint( $value ) ];
			if ( $id > 0 && $qty > 0 ) {
				$out[ $id ] = min( 9, max( $out[ $id ] ?? 0, $qty ) );
			}
		}

		return $out;
	}

	/** Extras this vehicle can have: those with no vehicle list, or whose list includes it. */
	public static function applicable( int $vehicle_id ): array {
		return array_values( array_filter( self::all(), static fn( array $e ): bool => ! $e['vehicles'] || in_array( $vehicle_id, $e['vehicles'], true ) ) );
	}

	/** @return int[] Mandatory extras for this vehicle: always in the price, the customer cannot remove them. */
	public static function mandatory_for( int $vehicle_id ): array {
		return array_column( array_filter( self::applicable( $vehicle_id ), static fn( array $e ): bool => $e['mandatory'] ), 'id' );
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Prices a set of extras for a rental length, returning the snapshot
	 * to store on the booking.
	 *
	 * @param int[] $ids Extra IDs.
	 * @return array{items: array<int, array{id: int, name: string, price: float, price_type: string, amount: float}>, total: float}
	 */
	public static function compute( array $ids, int $days ): array {
		$items = [];
		$total = 0.0;

		foreach ( self::quantities( $ids ) as $id => $qty ) {
			$extra = self::find( $id );

			if ( ! $extra ) {
				continue;
			}
			$qty = $extra['multiple'] ? $qty : 1;

			$amount = ( 'per_day' === $extra['price_type'] ? $extra['price'] * $days : $extra['price'] ) * $qty;
			if ( null !== $extra['max_price'] ) {
				$amount = min( $amount, $extra['max_price'] ); // e.g. regional tax charged for 10 days at most
			}

			$items[] = array_merge( $extra, [ 'quantity' => $qty, 'amount' => round( $amount, 2 ) ] );
			$total  += $amount;
		}

		return [
			'items' => $items,
			'total' => round( $total, 2 ),
		];
	}

	private static function shape( array $row ): array {
		return [
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'price'      => (float) $row['price'],
			'price_type' => (string) $row['price_type'],
			'tax_rate'   => null === ( $row['tax_rate'] ?? null ) ? null : (float) $row['tax_rate'],
			'is_fee'     => ! empty( $row['is_fee'] ),
			'max_price'  => null === ( $row['max_price'] ?? null ) ? null : (float) $row['max_price'],
			'mandatory'  => ! empty( $row['mandatory'] ),
			'vehicles'   => array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $row['vehicles'] ?? '' ) ) ) ) ),
			// The customer may book more than one (child seats, extra drivers); otherwise one at most.
			'multiple'   => ! empty( $row['multiple'] ),
			'image_id'   => (int) ( $row['image_id'] ?? 0 ) ?: null,
			'image'      => ! empty( $row['image_id'] ) ? ( wp_get_attachment_image_url( (int) $row['image_id'], 'medium' ) ?: null ) : null,
		];
	}
}
