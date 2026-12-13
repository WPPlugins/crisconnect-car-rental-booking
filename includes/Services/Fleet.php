<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Operational vehicle data: status, mileage, photo gallery, document
 * expiry alerts and the vehicle's history timeline.
 */
final class Fleet {

	public const META_STATUS       = '_drivebook_vehicle_status';
	public const META_MILEAGE      = '_drivebook_mileage';
	public const META_NEXT_SERVICE = '_drivebook_next_service_km';
	public const META_GALLERY      = '_drivebook_gallery';

	public const STATUSES = [ 'available', 'cleaning', 'maintenance', 'inactive' ];

	/** Days before an expiry date when the alert starts showing. */
	public const ALERT_DAYS = 30;

	/** Kilometres before the next service when the alert starts showing. */
	public const SERVICE_MARGIN_KM = 1000;

	/**
	 * A post's title exactly as typed. get_the_title() runs wptexturize,
	 * which turns "4x4" into an HTML entity and breaks PDFs, emails,
	 * calendar feeds and the app (which escapes text itself).
	 */
	public static function title( int $post_id ): string {
		return $post_id ? (string) get_post_field( 'post_title', $post_id, 'raw' ) : '';
	}

	public static function status( int $vehicle_id ): string {
		$status = (string) get_post_meta( $vehicle_id, self::META_STATUS, true );

		return in_array( $status, self::STATUSES, true ) ? $status : 'available';
	}

	/**
	 * @return int[] Attachment IDs, in display order.
	 */
	public static function gallery_ids( int $vehicle_id ): array {
		$ids = get_post_meta( $vehicle_id, self::META_GALLERY, true );

		return is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : [];
	}

	/**
	 * Main photo first, then the gallery, without duplicates.
	 *
	 * @return array<int, array{id: int, url: string, thumb: string}>
	 */
	public static function photos( int $vehicle_id, string $size = 'large' ): array {
		$ids = array_unique( array_filter( array_merge( [ (int) get_post_thumbnail_id( $vehicle_id ) ], self::gallery_ids( $vehicle_id ) ) ) );
		$out = [];

		foreach ( $ids as $id ) {
			$url = wp_get_attachment_image_url( $id, $size );

			if ( $url ) {
				$out[] = [
					'id'    => $id,
					'url'   => $url,
					'thumb' => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
				];
			}
		}

		return $out;
	}

	/** Keeps only real image attachments. */
	public static function save_gallery( int $vehicle_id, array $ids ): void {
		$valid = [];

		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			$attachment = $id > 0 ? get_post( $id ) : null;

			if ( $attachment && 'attachment' === $attachment->post_type && str_starts_with( (string) $attachment->post_mime_type, 'image/' ) ) {
				$valid[] = $id;
			}
		}

		update_post_meta( $vehicle_id, self::META_GALLERY, $valid );
	}

	/**
	 * Insurance/inspection expiring or expired and service due by mileage.
	 *
	 * @return array<int, array{type: string, level: string, value: string}>
	 */
	public static function alerts( int $vehicle_id ): array {
		$alerts = [];
		$today  = current_time( 'Y-m-d' );
		$soon   = gmdate( 'Y-m-d', strtotime( $today . ' +' . self::ALERT_DAYS . ' days' ) );

		foreach ( [ 'insurance' => '_drivebook_insurance_expiry', 'inspection' => '_drivebook_inspection_expiry' ] as $type => $key ) {
			$date = (string) get_post_meta( $vehicle_id, $key, true );

			if ( '' === $date ) {
				continue;
			}

			if ( $date < $today ) {
				$alerts[] = [ 'type' => $type, 'level' => 'danger', 'value' => $date ];
			} elseif ( $date <= $soon ) {
				$alerts[] = [ 'type' => $type, 'level' => 'warning', 'value' => $date ];
			}
		}

		$mileage = (int) get_post_meta( $vehicle_id, self::META_MILEAGE, true );
		$next    = (int) get_post_meta( $vehicle_id, self::META_NEXT_SERVICE, true );

		if ( $next > 0 && $mileage > 0 && $mileage >= $next - self::SERVICE_MARGIN_KM ) {
			$alerts[] = [
				'type'  => 'service',
				'level' => $mileage >= $next ? 'danger' : 'warning',
				'value' => (string) $next,
			];
		}

		$open = \DriveBook\Features::has( 'damages' ) ? Damages::open_count( $vehicle_id ) : 0;

		if ( $open > 0 ) {
			$alerts[] = [ 'type' => 'damage', 'level' => 'warning', 'value' => (string) $open ];
		}

		return $alerts;
	}

	/**
	 * Bookings and maintenance of a vehicle as one timeline, newest first.
	 *
	 * @return array<int, array{kind: string, id: int, date: string, end: string, title: string, status: string, amount: float}>
	 */
	public static function history( int $vehicle_id ): array {
		$events = [];

		$bookings = get_posts(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
				'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => Booking::META_VEHICLE,
						'value' => $vehicle_id,
					],
				],
			]
		);

		foreach ( $bookings as $post ) {
			$events[] = [
				'kind'   => 'booking',
				'id'     => $post->ID,
				'date'   => (string) get_post_meta( $post->ID, Booking::META_PICKUP, true ),
				'end'    => (string) get_post_meta( $post->ID, Booking::META_RETURN, true ),
				'title'  => (string) get_post_meta( $post->ID, Booking::META_CUSTOMER_NAME, true ),
				'status' => (string) get_post_meta( $post->ID, Booking::META_STATUS, true ),
				'amount' => (float) get_post_meta( $post->ID, Booking::META_TOTAL, true ),
			];
		}

		foreach ( \DriveBook\Features::has( 'maintenance' ) ? Maintenance::all( [ 'vehicle_id' => $vehicle_id ] ) : [] as $record ) {
			$events[] = [
				'kind'   => 'maintenance',
				'id'     => $record['id'],
				'date'   => $record['date_from'],
				'end'    => $record['date_to'],
				'title'  => $record['title'],
				'status' => $record['status'],
				'amount' => $record['cost'],
			];
		}

		foreach ( \DriveBook\Features::has( 'damages' ) ? Damages::all( [ 'vehicle_id' => $vehicle_id ] ) : [] as $damage ) {
			$events[] = [
				'kind'   => 'damage',
				'id'     => $damage['id'],
				'date'   => $damage['reported_at'],
				'end'    => '',
				'title'  => $damage['title'],
				'status' => $damage['status'],
				'amount' => $damage['charged_amount'],
			];
		}

		usort( $events, static fn( array $a, array $b ): int => strcmp( $b['date'], $a['date'] ) );

		return $events;
	}
}
