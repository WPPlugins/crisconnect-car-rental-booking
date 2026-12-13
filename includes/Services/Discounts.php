<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Duration discounts: "7+ days → -10%". The best matching rule
 * (highest min_days ≤ rental days) is applied to the rental amount.
 */
final class Discounts {

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_discounts';
	}

	/**
	 * @return array<int, array{id: int, min_days: int, percent: float}>
	 */
	public static function all(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY min_days ASC", $table ), ARRAY_A );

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

	public static function create( int $min_days, float $percent ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			[
				'min_days'   => max( 1, $min_days ),
				'percent'    => max( 0, $percent ),
				'created_at' => current_time( 'mysql' ),
			],
			[ '%d', '%f', '%s' ]
		);

		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, int $min_days, float $percent ): void {
		global $wpdb;

		$wpdb->update(
			self::table(),
			[
				'min_days' => max( 1, $min_days ),
				'percent'  => max( 0, $percent ),
			],
			[ 'id' => $id ],
			[ '%d', '%f' ],
			[ '%d' ]
		);
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	/** Best rule for a rental length, or null. */
	public static function best_for( int $days ): ?array {
		$best = null;

		foreach ( self::all() as $rule ) {
			if ( $rule['min_days'] <= $days && $rule['percent'] > 0 ) {
				if ( ! $best || $rule['min_days'] > $best['min_days'] ) {
					$best = $rule;
				}
			}
		}

		return $best;
	}

	private static function shape( array $row ): array {
		return [
			'id'       => (int) $row['id'],
			'min_days' => (int) $row['min_days'],
			'percent'  => (float) $row['percent'],
		];
	}
}
