<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Rental restrictions per date range: minimum/maximum rental days,
 * global or per vehicle. Enforced on the PUBLIC booking flow only —
 * backoffice staff can always override.
 */
final class Restrictions {

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_restrictions';
	}

	/**
	 * @return array<int, array{id: int, name: string, date_from: string, date_to: string, min_days: int, max_days: int, vehicle_id: int}>
	 */
	public static function all(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY date_from ASC", $table ), ARRAY_A );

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
	 * @param array{name: string, date_from: string, date_to: string, min_days: int, max_days: int, vehicle_id: int} $data
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			[
				'name'       => $data['name'],
				'date_from'  => $data['date_from'],
				'date_to'    => $data['date_to'],
				'min_days'   => max( 0, $data['min_days'] ),
				'max_days'   => max( 0, $data['max_days'] ),
				'vehicle_id' => max( 0, $data['vehicle_id'] ),
				'created_at' => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%s', '%d', '%d', '%d', '%s' ]
		);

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
				'min_days'   => max( 0, $data['min_days'] ),
				'max_days'   => max( 0, $data['max_days'] ),
				'vehicle_id' => max( 0, $data['vehicle_id'] ),
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s', '%d', '%d', '%d' ],
			[ '%d' ]
		);
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Checks a requested rental against every restriction overlapping the
	 * period. Returns a human-readable error, or null when allowed.
	 */
	public static function check( int $vehicle_id, \DateTimeImmutable $pickup, \DateTimeImmutable $return, int $days ): ?string {
		$error       = null;
		$pickup_day  = $pickup->format( 'Y-m-d' );
		$return_day  = $return->format( 'Y-m-d' );

		foreach ( self::all() as $restriction ) {
			if ( $restriction['vehicle_id'] > 0 && $restriction['vehicle_id'] !== $vehicle_id ) {
				continue;
			}

			if ( $pickup_day > $restriction['date_to'] || $return_day < $restriction['date_from'] ) {
				continue;
			}

			if ( $restriction['min_days'] > 0 && $days < $restriction['min_days'] ) {
				/* translators: %d: number of days. */
				$error = sprintf( __( 'Minimum rental for this period is %d days.', 'crisconnect-car-rental-booking' ), $restriction['min_days'] );
				break;
			}

			if ( $restriction['max_days'] > 0 && $days > $restriction['max_days'] ) {
				/* translators: %d: number of days. */
				$error = sprintf( __( 'Maximum rental for this period is %d days.', 'crisconnect-car-rental-booking' ), $restriction['max_days'] );
				break;
			}
		}

		/**
		 * Filters the restriction verdict for a requested rental.
		 *
		 * @param string|null        $error Error message or null when allowed.
		 * @param int                $vehicle_id Vehicle post ID.
		 * @param \DateTimeImmutable $pickup Pickup date/time.
		 * @param \DateTimeImmutable $return Return date/time.
		 * @param int                $days Billable days.
		 */
		return apply_filters( 'drivebook_restriction_check', $error, $vehicle_id, $pickup, $return, $days );
	}

	private static function shape( array $row ): array {
		return [
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'date_from'  => (string) $row['date_from'],
			'date_to'    => (string) $row['date_to'],
			'min_days'   => (int) $row['min_days'],
			'max_days'   => (int) $row['max_days'],
			'vehicle_id' => (int) $row['vehicle_id'],
		];
	}
}
