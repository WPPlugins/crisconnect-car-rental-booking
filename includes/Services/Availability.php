<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Availability engine: a vehicle is available for a period when no
 * calendar-blocking booking overlaps it. This is the single source of
 * truth used by the backoffice, the public booking form and the API.
 */
final class Availability {

	public static function is_available(
		int $vehicle_id,
		\DateTimeImmutable $pickup,
		\DateTimeImmutable $return,
		?int $exclude_booking_id = null
	): bool {
		$available = 'inactive' !== Fleet::status( $vehicle_id )
			&& ! ( \DriveBook\Features::has( 'maintenance' ) && Maintenance::blocks( $vehicle_id, $pickup, $return ) )
			&& ! self::blocked_by_overdue( $vehicle_id, $pickup, $exclude_booking_id )
			&& [] === self::overlapping_bookings( $vehicle_id, $pickup, $return, $exclude_booking_id );

		/**
		 * Filters the availability verdict for a vehicle and period.
		 *
		 * Pro/add-ons hook here for maintenance blocks, buffer times, etc.
		 *
		 * @param bool               $available Whether the vehicle is free.
		 * @param int                $vehicle_id Vehicle post ID.
		 * @param \DateTimeImmutable $pickup Pickup date/time.
		 * @param \DateTimeImmutable $return Return date/time.
		 */
		return (bool) apply_filters( 'drivebook_is_available', $available, $vehicle_id, $pickup, $return );
	}

	/**
	 * A rental still active after its return time means the car has not
	 * come back: its end date no longer protects the calendar, so it blocks
	 * pickups in the coming hours until staff record the collection.
	 */
	public static function blocked_by_overdue( int $vehicle_id, \DateTimeImmutable $pickup, ?int $exclude_booking_id = null ): bool {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );

		/**
		 * Filters how long (hours from now) an overdue rental keeps its
		 * vehicle unavailable for new pickups. Default 24.
		 *
		 * @param int $hours Hours.
		 */
		$hours = (int) apply_filters( 'drivebook_overdue_block_hours', 24 );

		if ( $pickup >= $now->modify( "+{$hours} hours" ) ) {
			return false;
		}

		$args = [
			'post_type'      => Booking::POST_TYPE,
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'AND',
				[
					'key'   => Booking::META_VEHICLE,
					'value' => $vehicle_id,
				],
				[
					'key'   => Booking::META_STATUS,
					'value' => 'active',
				],
				[
					'key'     => Booking::META_RETURN,
					'value'   => $now->format( 'Y-m-d H:i:s' ),
					'compare' => '<',
					'type'    => 'DATETIME',
				],
			],
		];

		if ( null !== $exclude_booking_id ) {
			$args['post__not_in'] = [ $exclude_booking_id ];
		}

		return [] !== get_posts( $args );
	}

	/**
	 * Booking IDs that overlap the given period on this vehicle.
	 *
	 * Overlap rule: existing pickup < requested return AND existing return > requested pickup.
	 *
	 * @return int[]
	 */
	public static function overlapping_bookings(
		int $vehicle_id,
		\DateTimeImmutable $pickup,
		\DateTimeImmutable $return,
		?int $exclude_booking_id = null
	): array {
		$args = [
			'post_type'      => Booking::POST_TYPE,
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'meta_query'     => [
				'relation' => 'AND',
				[
					'key'   => Booking::META_VEHICLE,
					'value' => $vehicle_id,
				],
				[
					'key'     => Booking::META_STATUS,
					'value'   => Booking::BLOCKING_STATUSES,
					'compare' => 'IN',
				],
				[
					'key'     => Booking::META_PICKUP,
					'value'   => $return->format( 'Y-m-d H:i:s' ),
					'compare' => '<',
					'type'    => 'DATETIME',
				],
				[
					'key'     => Booking::META_RETURN,
					'value'   => $pickup->format( 'Y-m-d H:i:s' ),
					'compare' => '>',
					'type'    => 'DATETIME',
				],
			],
		];

		if ( null !== $exclude_booking_id ) {
			$args['post__not_in'] = [ $exclude_booking_id ];
		}

		return array_map( 'intval', get_posts( $args ) );
	}
}
