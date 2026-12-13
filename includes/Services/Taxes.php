<?php
declare( strict_types=1 );

namespace DriveBook\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Tax rates (e.g. IVA 23%). The default rate applies to the whole quote:
 * rental days, one-way fee and extras. Whether listed prices already
 * include tax is controlled by the drivebook_prices_include_tax setting.
 */
final class Taxes {

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_taxes';
	}

	/**
	 * @return array<int, array{id: int, name: string, rate: float, is_default: bool}>
	 */
	public static function all(): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, rate, is_default FROM %i ORDER BY name ASC", $table ), ARRAY_A );

		return array_map( [ self::class, 'shape' ], $rows ?: [] );
	}

	public static function find( int $id ): ?array {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, name, rate, is_default FROM %i WHERE id = %d", $table, $id ),
			ARRAY_A
		);

		return $row ? self::shape( $row ) : null;
	}

	public static function default_tax(): ?array {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, rate, is_default FROM %i WHERE is_default = 1 LIMIT 1", $table ), ARRAY_A );

		return $row ? self::shape( $row ) : null;
	}

	public static function create( string $name, float $rate, bool $is_default ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			[
				'name'       => $name,
				'rate'       => max( 0, $rate ),
				'is_default' => $is_default ? 1 : 0,
				'created_at' => current_time( 'mysql' ),
			],
			[ '%s', '%f', '%d', '%s' ]
		);

		$id = (int) $wpdb->insert_id;

		if ( $is_default ) {
			self::make_default( $id );
		}

		return $id;
	}

	public static function update( int $id, string $name, float $rate, bool $is_default ): void {
		global $wpdb;

		$wpdb->update(
			self::table(),
			[
				'name'       => $name,
				'rate'       => max( 0, $rate ),
				'is_default' => $is_default ? 1 : 0,
			],
			[ 'id' => $id ],
			[ '%s', '%f', '%d' ],
			[ '%d' ]
		);

		if ( $is_default ) {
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

	/**
	 * Tax breakdown for a subtotal, or null when no default tax applies.
	 *
	 * Included mode: amount is carved out of the subtotal (total unchanged).
	 * Excluded mode: amount is added on top by the caller.
	 *
	 * @return array{name: string, rate: float, amount: float, included: bool}|null
	 */
	public static function apply( float $subtotal ): ?array {
		$tax = self::default_tax();

		if ( ! $tax || $tax['rate'] <= 0 ) {
			return null;
		}

		$included = \DriveBook\Settings::prices_include_tax();
		$amount   = $included
			? $subtotal * $tax['rate'] / ( 100 + $tax['rate'] )
			: $subtotal * $tax['rate'] / 100;

		return [
			'name'     => $tax['name'],
			'rate'     => $tax['rate'],
			'amount'   => round( $amount, 2 ),
			'included' => $included,
		];
	}

	private static function shape( array $row ): array {
		return [
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'rate'       => (float) $row['rate'],
			'is_default' => (bool) $row['is_default'],
		];
	}
}
