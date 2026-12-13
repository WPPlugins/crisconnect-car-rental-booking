<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;
use DriveBook\PostTypes\Vehicle;
use DriveBook\Taxonomies;

defined( 'ABSPATH' ) || exit;

/**
 * First-run setup for a new buyer: what is still missing, the public
 * booking page, and demo data that can be loaded and removed in one click.
 */
final class Setup {

	public const DONE_OPTION = 'drivebook_setup_done';
	public const DEMO_OPTION = 'drivebook_demo_data';
	public const PAGE_OPTION = 'drivebook_booking_page';

	public static function status(): array {
		$company  = (array) get_option( 'drivebook_company', [] );
		$page_id  = self::booking_page_id();
		$vehicles = (int) ( wp_count_posts( Vehicle::POST_TYPE )->publish ?? 0 );

		$steps = [
			'company'      => '' !== trim( (string) ( $company['name'] ?? '' ) ),
			'tax'          => null !== Taxes::default_tax(),
			'booking_page' => $page_id > 0,
			'invoicing'    => ! \DriveBook\Features::has( 'invoicing' ) || '' !== Invoicing::settings()['provider'],
			'vehicle'      => $vehicles > 0,
		];

		return [
			'done'         => (bool) get_option( self::DONE_OPTION ) || ! in_array( false, $steps, true ),
			'dismissed'    => (bool) get_option( self::DONE_OPTION ),
			'steps'        => $steps,
			'vehicles'     => $vehicles,
			'demo'         => (bool) get_option( self::DEMO_OPTION ),
			'booking_page' => $page_id ? [ 'id' => $page_id, 'title' => \DriveBook\Services\Fleet::title( $page_id ), 'url' => (string) get_permalink( $page_id ) ] : null,
			'pages'        => array_map(
				static fn( \WP_Post $p ): array => [ 'id' => $p->ID, 'title' => $p->post_title ?: '#' . $p->ID ],
				get_pages( [ 'post_status' => 'publish', 'number' => 200, 'sort_column' => 'post_title' ] ) ?: []
			),
		];
	}

	/** Page chosen in the settings, else the first published page with the booking form. */
	public static function booking_page_id(): int {
		global $wpdb;

		$page_id = (int) get_option( self::PAGE_OPTION, 0 );

		if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
			return $page_id;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC LIMIT 1",
				'%' . $wpdb->esc_like( '[crisconnect_car_rental' ) . '%',
				'%' . $wpdb->esc_like( '[drivebook_search' ) . '%'
			)
		);
	}

	/**
	 * Uses an existing page as the booking page (adding the form to it when
	 * missing), or creates a new one when $page_id is 0.
	 */
	public static function set_booking_page( int $page_id ): int|\WP_Error {
		$block = "<!-- wp:shortcode -->\n[crisconnect_car_rental]\n<!-- /wp:shortcode -->";

		if ( 0 === $page_id ) {
			$page_id = wp_insert_post(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => __( 'Book a vehicle', 'crisconnect-car-rental-booking' ),
					'post_content' => $block,
				],
				true
			);

			if ( is_wp_error( $page_id ) ) {
				return $page_id;
			}
		} else {
			$page = get_post( $page_id );

			if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
				return new \WP_Error( 'drivebook_not_found', __( 'Page not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
			}

			if ( ! has_shortcode( $page->post_content, 'crisconnect_car_rental' ) && ! has_shortcode( $page->post_content, 'drivebook_search' ) ) {
				wp_update_post( [ 'ID' => $page_id, 'post_content' => trim( $page->post_content . "\n\n" . $block ) ] );
			}
		}

		update_option( self::PAGE_OPTION, (int) $page_id );

		return (int) $page_id;
	}

	/* ---------- Demo data ---------- */

	/**
	 * Loads a small, realistic fleet with customers, bookings in every
	 * state, expenses and a partner, through the same REST endpoints the
	 * app uses. Everything created is recorded so it can be removed.
	 */
	public static function install_demo(): array|\WP_Error {
		if ( get_option( self::DEMO_OPTION ) ) {
			return new \WP_Error( 'drivebook_demo_exists', __( 'The demo data is already loaded.', 'crisconnect-car-rental-booking' ), [ 'status' => 409 ] );
		}

		$ids  = [ 'vehicles' => [], 'bookings' => [], 'locations' => [], 'extras' => [], 'partners' => [], 'expenses' => [], 'maintenance' => [], 'terms' => [], 'emails' => [] ];
		$post = [ self::class, 'demo_post' ];

		// Emails are silenced while loading: demo customers are not real people.
		add_filter( 'pre_wp_mail', '__return_true', 99 );

		foreach ( [ __( 'Economy', 'crisconnect-car-rental-booking' ), __( 'SUV', 'crisconnect-car-rental-booking' ), __( 'Convertible', 'crisconnect-car-rental-booking' ) ] as $name ) {
			$term = term_exists( $name, Taxonomies::CATEGORY ) ?: wp_insert_term( $name, Taxonomies::CATEGORY );
			if ( ! is_wp_error( $term ) ) {
				$ids['terms'][] = (int) $term['term_id'];
			}
		}

		$fleet = [
			[ 'Renault Clio 1.0 TCe', 0, [ 'brand' => 'Renault', 'model' => 'Clio', 'plate' => 'DM-01-AA', 'year' => 2023, 'transmission' => 'manual', 'fuel' => 'petrol', 'seats' => 5, 'doors' => 5, 'luggage' => 2, 'daily_rate' => '38', 'deposit' => '500', 'color' => __( 'White', 'crisconnect-car-rental-booking' ), 'mileage' => 28400, 'acquisition_price' => '16500' ] ],
			[ 'Fiat Panda Hybrid', 0, [ 'brand' => 'Fiat', 'model' => 'Panda', 'plate' => 'DM-02-BB', 'year' => 2022, 'transmission' => 'manual', 'fuel' => 'hybrid', 'seats' => 4, 'doors' => 5, 'luggage' => 1, 'daily_rate' => '32', 'deposit' => '400', 'color' => __( 'Red', 'crisconnect-car-rental-booking' ), 'mileage' => 41200, 'acquisition_price' => '13200' ] ],
			[ 'Peugeot 2008 Allure', 1, [ 'brand' => 'Peugeot', 'model' => '2008', 'plate' => 'DM-03-CC', 'year' => 2024, 'transmission' => 'automatic', 'fuel' => 'petrol', 'seats' => 5, 'doors' => 5, 'luggage' => 3, 'daily_rate' => '58', 'deposit' => '800', 'color' => __( 'Grey', 'crisconnect-car-rental-booking' ), 'mileage' => 12900, 'acquisition_price' => '26800' ] ],
			[ 'Dacia Duster 4x4', 1, [ 'brand' => 'Dacia', 'model' => 'Duster', 'plate' => 'DM-04-DD', 'year' => 2023, 'transmission' => 'manual', 'fuel' => 'diesel', 'seats' => 5, 'doors' => 5, 'luggage' => 3, 'daily_rate' => '52', 'deposit' => '700', 'color' => __( 'Green', 'crisconnect-car-rental-booking' ), 'mileage' => 35600, 'acquisition_price' => '21900' ] ],
			[ 'Fiat 500 Cabrio', 2, [ 'brand' => 'Fiat', 'model' => '500C', 'plate' => 'DM-05-EE', 'year' => 2024, 'transmission' => 'automatic', 'fuel' => 'hybrid', 'seats' => 4, 'doors' => 3, 'luggage' => 1, 'daily_rate' => '65', 'deposit' => '800', 'color' => __( 'Blue', 'crisconnect-car-rental-booking' ), 'mileage' => 8700, 'acquisition_price' => '22400' ] ],
		];

		foreach ( $fleet as [ $name, $term, $meta ] ) {
			$meta['insurance_expiry']  = wp_date( 'Y-m-d', time() + 200 * DAY_IN_SECONDS );
			$meta['inspection_expiry'] = wp_date( 'Y-m-d', time() + 320 * DAY_IN_SECONDS );
			$meta['acquisition_date']  = wp_date( 'Y-m-d', time() - 400 * DAY_IN_SECONDS );

			$vehicle = $post( 'vehicles', [ 'name' => $name, 'meta' => $meta, 'categories' => isset( $ids['terms'][ $term ] ) ? [ $ids['terms'][ $term ] ] : [] ] );
			if ( $vehicle ) {
				$ids['vehicles'][] = (int) $vehicle['id'];
			}
		}

		foreach ( [ [ __( 'Airport', 'crisconnect-car-rental-booking' ), 15 ], [ __( 'City office', 'crisconnect-car-rental-booking' ), 0 ] ] as [ $name, $fee ] ) {
			$location = $post( 'locations', [ 'name' => $name, 'one_way_fee' => $fee ] );
			if ( $location ) {
				$ids['locations'][] = (int) $location['id'];
			}
		}

		foreach ( [ [ __( 'Child seat', 'crisconnect-car-rental-booking' ), 20, 'fixed' ], [ __( 'GPS', 'crisconnect-car-rental-booking' ), 5, 'per_day' ], [ __( 'Additional driver', 'crisconnect-car-rental-booking' ), 25, 'fixed' ] ] as [ $name, $price, $type ] ) {
			$extra = $post( 'extras', [ 'name' => $name, 'price' => $price, 'price_type' => $type ] );
			if ( $extra ) {
				$ids['extras'][] = (int) $extra['id'];
			}
		}

		$partner = $post( 'partners', [ 'name' => __( 'Hotel Atlantic (demo)', 'crisconnect-car-rental-booking' ), 'code' => 'DEMOHOTEL', 'type' => 'hotel', 'commission_type' => 'percent', 'commission_value' => 10, 'commission_base' => 'net' ] );
		if ( $partner ) {
			$ids['partners'][] = (int) $partner['id'];
		}

		$ids = self::demo_activity( $ids );

		remove_filter( 'pre_wp_mail', '__return_true', 99 );
		update_option( self::DEMO_OPTION, $ids, false );

		return array_map( 'count', $ids );
	}

	/** REST call used to create demo records the same way the app does. */
	private static function demo_post( string $route, array $body ): ?array {
		$request = new \WP_REST_Request( 'POST', '/drivebook/v1/' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = rest_do_request( $request );

		return $response->is_error() ? null : (array) $response->get_data();
	}

	/**
	 * Bookings in every state, expenses and a service for the demo vehicles,
	 * dated around today.
	 */
	private static function demo_activity( array $ids ): array {
		$post = [ self::class, 'demo_post' ];
		$day  = static fn( int $offset, string $time = '10:00' ): string => wp_date( 'Y-m-d', time() + $offset * DAY_IN_SECONDS ) . ' ' . $time;

		$ids['bookings']    = [];
		$ids['emails']      = [];
		$ids['expenses']    = [];
		$ids['maintenance'] = [];

		$v = $ids['vehicles'];
		// [ vehicle index, pickup offset, return offset, status, customer, with partner ]
		$bookings = [
			[ 0, -40, -34, 'completed', [ 'Ana Martins', 'ana.martins' ], true ],
			[ 2, -30, -25, 'completed', [ 'James Walker', 'james.walker' ], false ],
			[ 4, -21, -18, 'completed', [ 'Sofia Almeida', 'sofia.almeida' ], true ],
			[ 1, -12, -8, 'completed', [ 'Lukas Becker', 'lukas.becker' ], false ],
			[ 3, -2, 4, 'active', [ 'Marie Dubois', 'marie.dubois' ], false ],
			[ 0, 0, 5, 'confirmed', [ 'Pedro Santos', 'pedro.santos' ], true ],
			[ 2, 3, 10, 'confirmed', [ 'Emma Johnson', 'emma.johnson' ], false ],
			[ 4, 7, 9, 'pending', [ 'Carlos Ferreira', 'carlos.ferreira' ], false ],
		];

		foreach ( $bookings as [ $index, $from, $to, $status, $customer, $with_partner ] ) {
			if ( ! isset( $v[ $index ] ) ) {
				continue;
			}

			$email   = $customer[1] . '@demo.drivebook.test';
			$booking = $post(
				'bookings',
				[
					'vehicle_id' => $v[ $index ],
					// Today's delivery is set late in the day so the demo never opens with it overdue.
					'pickup'     => $day( $from, 0 === $from ? '23:30' : '10:00' ),
					'return'     => $day( $to ),
					'status'     => $status,
					'extras'     => 0 === $index % 2 && $ids['extras'] ? [ $ids['extras'][1] ?? $ids['extras'][0] ] : [],
					'partner_id' => $with_partner && $ids['partners'] ? $ids['partners'][0] : 0,
					'customer'   => [ 'name' => $customer[0], 'email' => $email, 'phone' => '+351 9' . wp_rand( 10000000, 69999999 ) ],
				]
			);

			if ( $booking ) {
				$ids['bookings'][] = (int) $booking['id'];
				$ids['emails'][]   = $email;
			}
		}

		$expenses = [
			[ 0, 'fuel', 62.4, -33 ],
			[ 0, 'cleaning', 18, -34 ],
			[ 2, 'insurance', 410, -60 ],
			[ 3, 'tolls', 23.8, -10 ],
			[ 1, 'cleaning', 15, -8 ],
		];

		foreach ( $expenses as [ $index, $type, $amount, $offset ] ) {
			if ( isset( $v[ $index ] ) ) {
				$expense = $post( 'expenses', [ 'vehicle_id' => $v[ $index ], 'type' => $type, 'amount' => $amount, 'date' => wp_date( 'Y-m-d', time() + $offset * DAY_IN_SECONDS ), 'supplier' => __( 'Demo supplier', 'crisconnect-car-rental-booking' ) ] );
				if ( $expense ) {
					$ids['expenses'][] = (int) $expense['id'];
				}
			}
		}

		if ( isset( $v[1] ) ) {
			$service = $post( 'maintenance', [ 'vehicle_id' => $v[1], 'type' => 'service', 'title' => __( 'Annual service', 'crisconnect-car-rental-booking' ), 'status' => 'done', 'date_from' => $day( -6, '09:00' ), 'date_to' => $day( -6, '13:00' ), 'cost' => 185, 'blocks' => false ] );
			if ( $service ) {
				$ids['maintenance'][] = (int) $service['id'];
			}
		}

		return $ids;
	}

	/**
	 * Brings the demo back to "today": every booking, expense, service and
	 * damage of the demo vehicles is replaced by a fresh set. Vehicles (and
	 * their photos), locations, extras and the partner are kept.
	 */
	public static function refresh_demo(): array|\WP_Error {
		global $wpdb;

		$ids = get_option( self::DEMO_OPTION );

		if ( ! is_array( $ids ) ) {
			return new \WP_Error( 'drivebook_no_demo', __( 'There is no demo data to remove.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$vehicles = array_values( array_filter( array_map( 'intval', (array) ( $ids['vehicles'] ?? [] ) ), static fn( int $id ): bool => Vehicle::POST_TYPE === get_post_type( $id ) ) );

		if ( ! $vehicles ) {
			return new \WP_Error( 'drivebook_no_demo', __( 'The demo vehicles no longer exist. Remove the demo data and load it again.', 'crisconnect-car-rental-booking' ), [ 'status' => 409 ] );
		}

		add_filter( 'pre_wp_mail', '__return_true', 99 );

		$bookings = get_posts(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => [ [ 'key' => Booking::META_VEHICLE, 'value' => $vehicles, 'compare' => 'IN' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			]
		);

		foreach ( $bookings as $id ) {
			self::delete_booking( (int) $id );
		}

		foreach ( $vehicles as $id ) {
			self::clear_vehicle_records( $id );
			update_post_meta( $id, Fleet::META_STATUS, 'available' );
		}

		self::delete_demo_customers( (array) ( $ids['emails'] ?? [] ) );

		$ids['vehicles'] = $vehicles;
		$ids             = self::demo_activity( $ids );

		remove_filter( 'pre_wp_mail', '__return_true', 99 );
		update_option( self::DEMO_OPTION, $ids, false );

		return array_map( 'count', $ids );
	}

	private static function delete_booking( int $id ): void {
		global $wpdb;

		$prefix = $wpdb->prefix . 'drivebook_';
		$docs   = \DriveBook\Features::has( 'documents' );

		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE booking_id = %d', $prefix . 'contracts', $id ) ) as $contract_id ) {
			$docs && Documents::delete_for_entity( 'contract', (int) $contract_id );
		}
		$wpdb->delete( "{$prefix}contracts", [ 'booking_id' => $id ] );
		$wpdb->delete( "{$prefix}drivers", [ 'booking_id' => $id ] );
		$wpdb->delete( "{$prefix}invoices", [ 'booking_id' => $id ] );
		$wpdb->delete( "{$prefix}damages", [ 'booking_id' => $id ] );
		$docs && Documents::delete_for_entity( 'booking', $id );
		wp_delete_post( $id, true );
	}

	/** Damages, maintenance and expenses of a vehicle. */
	private static function clear_vehicle_records( int $id ): void {
		global $wpdb;

		foreach ( \DriveBook\Features::has( 'damages' ) ? Damages::all( [ 'vehicle_id' => $id ] ) : [] as $damage ) {
			Damages::delete( $damage['id'] );
		}
		foreach ( \DriveBook\Features::has( 'maintenance' ) ? Maintenance::all( [ 'vehicle_id' => $id ] ) : [] as $record ) {
			Maintenance::delete( $record['id'] );
		}
		$wpdb->delete( $wpdb->prefix . 'drivebook_vehicle_costs', [ 'vehicle_id' => $id ] );
	}

	private static function delete_demo_customers( array $emails ): void {
		foreach ( $emails as $email ) {
			$customer = Customers::find_by_email( (string) $email );
			if ( $customer ) {
				\DriveBook\Features::has( 'documents' ) && Documents::delete_for_entity( 'customer', $customer['id'] );
				Customers::delete( $customer['id'] );
			}
		}
	}

	/** Removes everything install_demo() created (and what was attached to it). */
	public static function remove_demo(): true|\WP_Error {
		global $wpdb;

		$ids = get_option( self::DEMO_OPTION );

		if ( ! is_array( $ids ) ) {
			return new \WP_Error( 'drivebook_no_demo', __( 'There is no demo data to remove.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$prefix = $wpdb->prefix . 'drivebook_';
		$docs   = \DriveBook\Features::has( 'documents' );

		foreach ( (array) ( $ids['bookings'] ?? [] ) as $id ) {
			if ( Booking::POST_TYPE === get_post_type( $id ) ) {
				self::delete_booking( (int) $id );
			}
		}

		foreach ( (array) ( $ids['vehicles'] ?? [] ) as $id ) {
			if ( Vehicle::POST_TYPE !== get_post_type( $id ) ) {
				continue;
			}
			self::clear_vehicle_records( (int) $id );
			$docs && Documents::delete_for_entity( 'vehicle', (int) $id );
			wp_delete_post( (int) $id, true );
		}

		self::delete_demo_customers( (array) ( $ids['emails'] ?? [] ) );

		foreach ( [ 'locations', 'extras', 'partners' ] as $table ) {
			foreach ( (array) ( $ids[ $table ] ?? [] ) as $id ) {
				$wpdb->delete( $prefix . $table, [ 'id' => (int) $id ] );
			}
		}

		foreach ( (array) ( $ids['terms'] ?? [] ) as $term_id ) {
			$term = get_term( (int) $term_id, Taxonomies::CATEGORY );
			if ( $term instanceof \WP_Term && 0 === (int) $term->count ) {
				wp_delete_term( (int) $term_id, Taxonomies::CATEGORY );
			}
		}

		delete_option( self::DEMO_OPTION );

		return true;
	}
}
