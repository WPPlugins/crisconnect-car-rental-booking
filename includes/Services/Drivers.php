<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Drivers authorised on a booking (main + additional), stored in the
 * drivebook_drivers table with their licence data.
 */
final class Drivers {

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_drivers';
	}

	/**
	 * @return array<int, array{id: int, booking_id: int, full_name: string, birth_date: string, license_number: string, license_issue_date: string, license_expiry: string, email: string, phone: string, is_primary: bool}>
	 */
	public static function for_booking( int $booking_id ): array {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE booking_id = %d ORDER BY is_primary DESC, id ASC", $table, $booking_id ),
			ARRAY_A
		);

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

	public static function create( int $booking_id, array $data ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			array_merge(
				self::row( $data, $booking_id ),
				[
					'booking_id' => $booking_id,
					'created_at' => current_time( 'mysql' ),
				]
			)
		);

		$id = (int) $wpdb->insert_id;

		if ( ! empty( $data['is_primary'] ) ) {
			self::make_primary( $booking_id, $id );
		}

		return $id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;

		$driver = self::find( $id );

		if ( ! $driver ) {
			return;
		}

		$wpdb->update( self::table(), self::row( $data, (int) $driver['booking_id'] ), [ 'id' => $id ], null, [ '%d' ] );

		if ( ! empty( $data['is_primary'] ) ) {
			self::make_primary( $driver['booking_id'], $id );
		}
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	private static function make_primary( int $booking_id, int $id ): void {
		global $wpdb;

		$table = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET is_primary = 0 WHERE booking_id = %d AND id != %d", $table, $booking_id, $id ) );
	}

	private static function row( array $data, int $booking_id ): array {
		$country = (string) ( Customers::find( (int) get_post_meta( $booking_id, Booking::META_CUSTOMER_ID, true ) )['country'] ?? '' );
		$date = static fn( mixed $v ): ?string => is_string( $v ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : null;

		return [
			'full_name'      => (string) ( $data['full_name'] ?? '' ),
			'birth_date'     => $date( $data['birth_date'] ?? null ),
			'license_number' => (string) ( $data['license_number'] ?? '' ),
			'license_issue_date' => $date( $data['license_issue_date'] ?? null ),
			'license_expiry' => $date( $data['license_expiry'] ?? null ),
			'email'          => (string) ( $data['email'] ?? '' ),
			'phone'          => Customers::phone( (string) ( $data['phone'] ?? '' ), $country ),
			'is_primary'     => empty( $data['is_primary'] ) ? 0 : 1,
		];
	}

	private static function shape( array $row ): array {
		return [
			'id'             => (int) $row['id'],
			'booking_id'     => (int) $row['booking_id'],
			'full_name'      => (string) $row['full_name'],
			'birth_date'     => (string) ( $row['birth_date'] ?? '' ),
			'license_number' => (string) $row['license_number'],
			'license_issue_date' => (string) ( $row['license_issue_date'] ?? '' ),
			'license_expiry' => (string) ( $row['license_expiry'] ?? '' ),
			'email'          => (string) ( $row['email'] ?? '' ),
			'phone'          => (string) ( $row['phone'] ?? '' ),
			'is_primary'     => (bool) $row['is_primary'],
		];
	}
}
