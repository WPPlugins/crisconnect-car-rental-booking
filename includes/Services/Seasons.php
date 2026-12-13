<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Seasonal pricing: each season applies a percentage adjustment to the
 * vehicle's daily rate (e.g. Summer +25%, Winter -15%), to every vehicle or
 * only to the vehicles it lists. Rentals are priced DAY BY DAY, so periods
 * spanning seasons charge each day at the correct rate.
 */
final class Seasons {

	/** @var array|null Request-level cache. */
	private static ?array $cache = null;

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_seasons';
	}

	/**
	 * @return array<int, array{id: int, name: string, date_from: string, date_to: string, adjustment: float, vehicle_ids: int[]}>
	 */
	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY date_from ASC", $table ), ARRAY_A );

		self::$cache = array_map( [ self::class, 'shape' ], $rows ?: [] );

		return self::$cache;
	}

	public static function find( int $id ): ?array {
		foreach ( self::all() as $season ) {
			if ( $season['id'] === $id ) {
				return $season;
			}
		}

		return null;
	}

	/**
	 * @param array{name: string, date_from: string, date_to: string, adjustment: float, vehicle_ids?: int[]} $data
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			[
				'name'       => $data['name'],
				'date_from'  => $data['date_from'],
				'date_to'    => $data['date_to'],
				'adjustment'  => $data['adjustment'],
				'vehicle_ids' => implode( ',', array_map( 'intval', $data['vehicle_ids'] ?? [] ) ),
				'created_at'  => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%s', '%f', '%s', '%s' ]
		);

		self::$cache = null;

		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;

		$wpdb->update(
			self::table(),
			[
				'name'       => $data['name'],
				'date_from'  => $data['date_from'],
				'date_to'    => $data['date_to'],
				'adjustment'  => $data['adjustment'],
				'vehicle_ids' => implode( ',', array_map( 'intval', $data['vehicle_ids'] ?? [] ) ),
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s', '%f', '%s' ],
			[ '%d' ]
		);

		self::$cache = null;
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		self::$cache = null;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Percentage adjustment for a calendar day (Y-m-d) and vehicle: the first
	 * season covering the day that applies to every vehicle or lists this one.
	 * 0 when no season.
	 */
	public static function adjustment_for( string $day, int $vehicle_id = 0 ): float {
		foreach ( self::all() as $season ) {
			if ( $season['vehicle_ids'] && ! in_array( $vehicle_id, $season['vehicle_ids'], true ) ) {
				continue;
			}

			if ( $day >= $season['date_from'] && $day <= $season['date_to'] ) {
				return $season['adjustment'];
			}
		}

		return 0.0;
	}

	private static function shape( array $row ): array {
		return [
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'date_from'  => (string) $row['date_from'],
			'date_to'    => (string) $row['date_to'],
			'adjustment'  => (float) $row['adjustment'],
			'vehicle_ids' => array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $row['vehicle_ids'] ?? '' ) ) ) ) ),
		];
	}
}
