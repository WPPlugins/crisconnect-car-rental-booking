<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Customer records (custom table). Bookings link to a customer via
 * _drivebook_customer_id; the booking keeps its own contact snapshot so
 * history survives later edits to the customer profile.
 */
final class Customers {

	public const FIELDS = [ 'name', 'email', 'phone', 'nif', 'address', 'country', 'birth_date', 'id_document', 'id_document_expiry', 'id_document_issuer', 'birth_place', 'license_number', 'license_issue_date', 'license_expiry', 'notes' ];

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'drivebook_customers';
	}

	/**
	 * @return array<int, array>
	 */
	public static function all( string $search = '' ): array {
		global $wpdb;

		$table = self::table();

		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE name LIKE %s OR email LIKE %s OR phone LIKE %s OR nif LIKE %s ORDER BY name ASC",
					$table,
					$like,
					$like,
					$like,
					$like
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY name ASC", $table ), ARRAY_A );
		}

		$stats = self::stats();

		return array_map(
			static function ( array $row ) use ( $stats ): array {
				$customer = self::shape( $row );

				return array_merge( $customer, $stats[ $customer['id'] ] ?? [ 'bookings' => 0, 'spent' => 0.0 ] );
			},
			$rows ?: []
		);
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

	public static function find_by_email( string $email ): ?array {
		global $wpdb;

		if ( '' === $email ) {
			return null;
		}

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE email = %s LIMIT 1", $table, $email ),
			ARRAY_A
		);

		return $row ? self::shape( $row ) : null;
	}

	public static function create( array $data ): int {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			array_merge( self::row( $data ), [ 'created_at' => current_time( 'mysql' ) ] )
		);

		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;

		$wpdb->update( self::table(), self::row( $data ), [ 'id' => $id ], null, [ '%d' ] );
	}

	/** Booking states whose contact data follows the customer record; finished ones keep theirs. */
	public const OPEN_STATUSES = [ 'pending', 'confirmed', 'active' ];

	/**
	 * Copies the customer's current contact data onto their bookings that
	 * have not finished yet. Completed and cancelled bookings keep the data
	 * they were made with; signed contracts and invoices have their own copy.
	 *
	 * @return int Bookings updated.
	 */
	public static function sync_open_bookings( int $id ): int {
		$customer = self::find( $id );

		if ( ! $customer ) {
			return 0;
		}

		$fields = [
			Booking::META_CUSTOMER_NAME  => $customer['name'],
			Booking::META_CUSTOMER_EMAIL => $customer['email'],
			Booking::META_CUSTOMER_PHONE => $customer['phone'],
			Booking::META_CUSTOMER_NIF   => $customer['nif'],
		];
		$count  = 0;

		foreach ( self::bookings( $id ) as $booking ) {
			if ( ! in_array( $booking['status'], self::OPEN_STATUSES, true ) ) {
				continue;
			}

			foreach ( $fields as $key => $value ) {
				update_post_meta( $booking['id'], $key, $value );
			}

			if ( get_post_field( 'post_title', $booking['id'], 'raw' ) !== $customer['name'] ) {
				wp_update_post( [ 'ID' => $booking['id'], 'post_title' => $customer['name'] ] );
			}

			++$count;
		}

		return $count;
	}

	public static function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
	}

	/**
	 * Links booking contact data to a customer record, creating or
	 * enriching it. Matching order: the booking's current customer (if the
	 * email still matches or is empty), then email, then a new record.
	 * Existing profile fields are only filled, never blanked.
	 *
	 * @param array{name: string, email?: string, phone?: string, nif?: string} $contact
	 */
	public static function upsert( array $contact, int $current_id = 0 ): int {
		$email    = (string) ( $contact['email'] ?? '' );
		$customer = null;

		if ( $current_id > 0 ) {
			$current = self::find( $current_id );

			if ( $current && ( '' === $email || 0 === strcasecmp( $email, $current['email'] ) ) ) {
				$customer = $current;
			}
		}

		$customer ??= self::find_by_email( $email );

		if ( ! $customer ) {
			return self::create( $contact );
		}

		$merged = $customer;

		foreach ( [ 'name', 'email', 'phone', 'nif' ] as $field ) {
			$value = (string) ( $contact[ $field ] ?? '' );

			if ( '' !== $value ) {
				$merged[ $field ] = $value;
			}
		}

		if ( $merged !== $customer ) {
			self::update( $customer['id'], $merged );
		}

		return $customer['id'];
	}

	/**
	 * Adds details sent from the public form without replacing what is on file:
	 * anyone can type another customer's email, so documents already recorded
	 * (checked by staff) are never overwritten from outside.
	 *
	 * @param array<string, string> $details Customers::FIELDS => value.
	 */
	public static function fill_blanks( int $id, array $details ): void {
		$customer = self::find( $id );

		if ( ! $customer ) {
			return;
		}

		$merged = $customer;

		foreach ( array_intersect_key( $details, array_flip( self::FIELDS ) ) as $field => $value ) {
			if ( '' === trim( (string) $merged[ $field ] ) && '' !== trim( (string) $value ) ) {
				$merged[ $field ] = (string) $value;
			}
		}

		if ( $merged !== $customer ) {
			self::update( $id, $merged );
		}
	}

	/**
	 * Sets document and address fields typed by staff on a booking (they may
	 * correct or clear what is on file, unlike fill_blanks for the public form).
	 *
	 * @param array<string, string> $fields Subset of FIELDS.
	 */
	public static function set_fields( int $id, array $fields ): void {
		$customer = self::find( $id );

		if ( ! $customer ) {
			return;
		}

		$merged = array_merge( $customer, array_intersect_key( $fields, array_flip( self::FIELDS ) ) );

		if ( $merged !== $customer ) {
			self::update( $id, $merged );
		}
	}

	/**
	 * Bookings of a customer, newest pickup first.
	 *
	 * @return array<int, array{id: int, vehicle_name: string, pickup: string, return: string, status: string, total: float}>
	 */
	public static function bookings( int $customer_id ): array {
		$posts = get_posts(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
				'meta_key'    => Booking::META_PICKUP, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'orderby'     => 'meta_value',
				'order'       => 'DESC',
				'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => Booking::META_CUSTOMER_ID,
						'value' => $customer_id,
					],
				],
			]
		);

		return array_map(
			static function ( \WP_Post $post ): array {
				$vehicle_id = (int) get_post_meta( $post->ID, Booking::META_VEHICLE, true );

				return [
					'id'           => $post->ID,
					'vehicle_name' => $vehicle_id && get_post( $vehicle_id ) ? \DriveBook\Services\Fleet::title( $vehicle_id ) : '',
					'pickup'       => (string) get_post_meta( $post->ID, Booking::META_PICKUP, true ),
					'return'       => (string) get_post_meta( $post->ID, Booking::META_RETURN, true ),
					'status'       => (string) get_post_meta( $post->ID, Booking::META_STATUS, true ),
					'total'        => (float) get_post_meta( $post->ID, Booking::META_TOTAL, true ),
				];
			},
			$posts
		);
	}

	/**
	 * Booking count and revenue (cancelled excluded) per customer, in one query.
	 *
	 * @return array<int, array{bookings: int, spent: float}>
	 */
	public static function stats(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.meta_value AS customer_id,
					COUNT(p.ID) AS bookings,
					COALESCE(SUM(CASE WHEN s.meta_value = 'cancelled' THEN 0 ELSE t.meta_value END), 0) AS spent
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = 'publish'
				GROUP BY c.meta_value",
				Booking::META_CUSTOMER_ID,
				Booking::META_TOTAL,
				Booking::META_STATUS,
				Booking::POST_TYPE
			),
			ARRAY_A
		);

		$stats = [];

		foreach ( $rows ?: [] as $row ) {
			$stats[ (int) $row['customer_id'] ] = [
				'bookings' => (int) $row['bookings'],
				'spent'    => round( (float) $row['spent'], 2 ),
			];
		}

		return $stats;
	}

	/** Links bookings created before customers existed. Idempotent. */
	public static function backfill(): void {
		$ids = get_posts(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => Booking::META_CUSTOMER_ID,
						'compare' => 'NOT EXISTS',
					],
				],
			]
		);

		foreach ( $ids as $booking_id ) {
			$name = (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_NAME, true );

			if ( '' === $name ) {
				continue;
			}

			$customer_id = self::upsert(
				[
					'name'  => $name,
					'email' => (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_EMAIL, true ),
					'phone' => (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_PHONE, true ),
				]
			);

			update_post_meta( $booking_id, Booking::META_CUSTOMER_ID, $customer_id );
		}
	}

	/** Country (ISO code or name in PT/EN/FR, no accents, lower case) → dialling code. */
	private const DIAL = [
		'351' => [ 'pt', 'prt', 'portugal' ],
		'33'  => [ 'fr', 'fra', 'france', 'franca' ],
		'34'  => [ 'es', 'esp', 'spain', 'espanha', 'espagne', 'espana' ],
		'44'  => [ 'gb', 'uk', 'gbr', 'united kingdom', 'reino unido', 'royaume-uni', 'england', 'inglaterra', 'scotland', 'wales' ],
		'49'  => [ 'de', 'deu', 'germany', 'alemanha', 'allemagne', 'deutschland' ],
		'39'  => [ 'it', 'ita', 'italy', 'italia', 'italie' ],
		'31'  => [ 'nl', 'nld', 'netherlands', 'paises baixos', 'holanda', 'pays-bas' ],
		'32'  => [ 'be', 'bel', 'belgium', 'belgica', 'belgique' ],
		'41'  => [ 'ch', 'che', 'switzerland', 'suica', 'suisse' ],
		'43'  => [ 'at', 'aut', 'austria', 'autriche' ],
		'353' => [ 'ie', 'irl', 'ireland', 'irlanda', 'irlande' ],
		'352' => [ 'lu', 'lux', 'luxembourg', 'luxemburgo' ],
		'48'  => [ 'pl', 'pol', 'poland', 'polonia', 'pologne' ],
		'46'  => [ 'se', 'swe', 'sweden', 'suecia', 'suede' ],
		'45'  => [ 'dk', 'dnk', 'denmark', 'dinamarca', 'danemark' ],
		'47'  => [ 'no', 'nor', 'norway', 'noruega', 'norvege' ],
		'358' => [ 'fi', 'fin', 'finland', 'finlandia', 'finlande' ],
		'420' => [ 'cz', 'cze', 'czechia', 'czech republic', 'chequia', 'republica checa', 'tchequie' ],
		'1'   => [ 'us', 'usa', 'united states', 'estados unidos', 'etats-unis', 'ca', 'can', 'canada' ],
		'55'  => [ 'br', 'bra', 'brazil', 'brasil', 'bresil' ],
	];

	/**
	 * Number typed without country code gets the customer's country code, so it can be
	 * dialled and messaged from anywhere: a foreign country's code (national leading 0
	 * dropped, except Italy), or +351 for a Portuguese number (9 digits starting with 2, 3
	 * or 9) when the country is Portugal or unknown. Anything else stays as typed.
	 */
	public static function phone( string $phone, string $country = '' ): string {
		$phone  = trim( $phone );
		$digits = (string) preg_replace( '/[\s.\-()\/]/', '', $phone );
		$c      = strtolower( remove_accents( trim( $country ) ) );
		$code   = '';

		foreach ( self::DIAL as $dial => $names ) {
			if ( in_array( $c, $names, true ) ) {
				$code = (string) $dial;
				break;
			}
		}

		if ( '' !== $code && '351' !== $code && preg_match( '/^\d{6,12}$/', $digits ) ) {
			$national = '39' === $code ? $digits : ltrim( $digits, '0' );
			return '+' . $code . ' ' . $national;
		}

		return ( '' === $code || '351' === $code ) && preg_match( '/^[239]\d{8}$/', $digits )
			? '+351 ' . substr( $digits, 0, 3 ) . ' ' . substr( $digits, 3, 3 ) . ' ' . substr( $digits, 6 )
			: $phone;
	}

	private static function row( array $data ): array {
		$date = static fn( mixed $v ): ?string => is_string( $v ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : null;

		return [
			'name'           => (string) ( $data['name'] ?? '' ),
			'email'          => (string) ( $data['email'] ?? '' ),
			'phone'          => self::phone( (string) ( $data['phone'] ?? '' ), (string) ( $data['country'] ?? '' ) ),
			'nif'            => (string) ( $data['nif'] ?? '' ),
			'address'        => (string) ( $data['address'] ?? '' ),
			'country'        => (string) ( $data['country'] ?? '' ),
			'birth_date'     => $date( $data['birth_date'] ?? null ),
			'id_document'    => (string) ( $data['id_document'] ?? '' ),
			'id_document_expiry' => $date( $data['id_document_expiry'] ?? null ),
			'id_document_issuer' => (string) ( $data['id_document_issuer'] ?? '' ),
			'birth_place'    => (string) ( $data['birth_place'] ?? '' ),
			'license_number' => (string) ( $data['license_number'] ?? '' ),
			'license_issue_date' => $date( $data['license_issue_date'] ?? null ),
			'license_expiry' => $date( $data['license_expiry'] ?? null ),
			'notes'          => (string) ( $data['notes'] ?? '' ),
		];
	}

	private static function shape( array $row ): array {
		$customer = [ 'id' => (int) $row['id'] ];

		foreach ( self::FIELDS as $field ) {
			$customer[ $field ] = (string) ( $row[ $field ] ?? '' );
		}

		return $customer;
	}
}
