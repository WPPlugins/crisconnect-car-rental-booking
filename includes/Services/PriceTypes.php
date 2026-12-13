<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Price types ("fares"): alternative rates such as Full Insurance,
 * charged as a percentage of the rental or a fixed amount per day.
 * The default one is applied automatically when none is chosen.
 */
final class PriceTypes {

	public const MODES = [ 'percent', 'per_day' ];

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_price_types';
	}

	/**
	 * @return array<int, array{id: int, name: string, mode: string, amount: float, is_default: bool}>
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

	public static function default_type(): ?array {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE is_default = 1 LIMIT 1", $table ), ARRAY_A );

		return $row ? self::shape( $row ) : null;
	}

	/**
	 * @param array{name: string, mode: string, amount: float, is_default: bool} $data
	 */
	public static function create( array $data ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			[
				'name'       => $data['name'],
				'mode'       => in_array( $data['mode'], self::MODES, true ) ? $data['mode'] : 'percent',
				'amount'     => max( 0, $data['amount'] ),
				'is_default' => $data['is_default'] ? 1 : 0,
				'created_at' => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%f', '%d', '%s' ]
		);

		$id = (int) $wpdb->insert_id;

		if ( $data['is_default'] ) {
			self::make_default( $id );
		}

		return $id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;

		$wpdb->update(
			self::table(),
			[
				'name'       => $data['name'],
				'mode'       => in_array( $data['mode'], self::MODES, true ) ? $data['mode'] : 'percent',
				'amount'     => max( 0, $data['amount'] ),
				'is_default' => $data['is_default'] ? 1 : 0,
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%f', '%d' ],
			[ '%d' ]
		);

		if ( $data['is_default'] ) {
			self::make_default( $id );
		}
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	private static function make_default( int $id ): void {
		global $wpdb;

		$table = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET is_default = 0 WHERE id != %d", $table, $id ) );
	}

	private static function shape( array $row ): array {
		return [
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'mode'       => (string) $row['mode'],
			'amount'     => (float) $row['amount'],
			'is_default' => (bool) $row['is_default'],
		];
	}
}
