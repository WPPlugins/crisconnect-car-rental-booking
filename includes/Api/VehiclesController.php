<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Capabilities;
use DriveBook\PostTypes\Vehicle;
use DriveBook\Services\Fleet;
use DriveBook\Services\Pricing;
use DriveBook\Taxonomies;

defined( 'ABSPATH' ) || exit;

/**
 * REST CRUD for vehicles and their categories. Backs the admin app.
 */
final class VehiclesController {

	private const META_TYPES = [
		'brand'        => 'text',
		'model'        => 'text',
		'plate'        => 'text',
		'year'         => 'number',
		'transmission' => 'select',
		'fuel'         => 'select',
		'seats'        => 'number',
		'doors'        => 'number',
		'luggage'      => 'number',
		'daily_rate'   => 'price',
		'rate_tiers'   => 'tiers',
		'deposit'      => 'price',
		'vehicle_status'    => 'select',
		'color'             => 'text',
		'vin'               => 'text',
		'mileage'           => 'number',
		'next_service_km'   => 'number',
		'insurance_expiry'  => 'date',
		'inspection_expiry' => 'date',
		'acquisition_date'  => 'date',
		'acquisition_price' => 'price',
		// What the customer reads (website and partner API).
		'group'             => 'text',
		'summary'           => 'text',
		'features'          => 'longtext',
		'description'       => 'longtext',
	];

	/** Only visible to users with the finance capability. */
	private const FINANCE_META = [ 'acquisition_price' ];

	private const SELECT_OPTIONS = [
		'transmission' => [ 'manual', 'automatic' ],
		'fuel'         => [ 'petrol', 'diesel', 'hybrid', 'electric' ],
		'vehicle_status' => Fleet::STATUSES,
	];

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/vehicles',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'index' ],
					'permission_callback' => [ self::class, 'can_view' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, 'create' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/vehicles/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'show' ],
					'permission_callback' => [ self::class, 'can_view' ],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ self::class, 'update' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/vehicles/(?P<id>\d+)/operational',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ self::class, 'update_operational' ],
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::MAINTENANCE ),
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/vehicles/(?P<id>\d+)/history',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'history' ],
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::ACCESS ),
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/vehicle-categories',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'categories' ],
					'permission_callback' => [ self::class, 'can_view' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, 'create_category' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);
	}

	public static function can_view(): bool {
		return current_user_can( \DriveBook\Capabilities::ACCESS );
	}

	public static function can_manage(): bool {
		return current_user_can( \DriveBook\Capabilities::FLEET );
	}

	public static function index(): \WP_REST_Response {
		$posts = get_posts(
			[
				'post_type'   => Vehicle::POST_TYPE,
				'post_status' => [ 'publish', 'draft' ],
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			]
		);

		return rest_ensure_response( array_map( [ self::class, 'item' ], $posts ) );
	}

	public static function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		return rest_ensure_response( self::item( $post ) );
	}

	public static function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error(
				'drivebook_missing_name',
				__( 'Vehicle name is required.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 400 ]
			);
		}

		$post_id = wp_insert_post(
			[
				'post_type'   => Vehicle::POST_TYPE,
				'post_title'  => $name,
				'post_status' => 'publish',
			],
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$error = self::invalid_meta( (array) $request->get_param( 'meta' ) );

		if ( $error ) {
			wp_delete_post( $post_id, true );
			return $error;
		}

		self::save_meta( $post_id, (array) $request->get_param( 'meta' ) );
		self::save_categories( $post_id, $request->get_param( 'categories' ) );
		self::save_thumbnail( $post_id, $request->get_param( 'thumbnail_id' ) );

		if ( is_array( $request->get_param( 'gallery' ) ) ) {
			Fleet::save_gallery( $post_id, $request->get_param( 'gallery' ) );
		}

		return rest_ensure_response( self::item( get_post( $post_id ) ) );
	}

	public static function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' !== $name && $name !== $post->post_title ) {
			wp_update_post(
				[
					'ID'         => $post->ID,
					'post_title' => $name,
				]
			);
		}

		$error = self::invalid_meta( (array) $request->get_param( 'meta' ) );

		if ( $error ) {
			return $error;
		}

		self::save_meta( $post->ID, (array) $request->get_param( 'meta' ) );
		self::save_categories( $post->ID, $request->get_param( 'categories' ) );
		self::save_thumbnail( $post->ID, $request->get_param( 'thumbnail_id' ) );

		if ( is_array( $request->get_param( 'gallery' ) ) ) {
			Fleet::save_gallery( $post->ID, $request->get_param( 'gallery' ) );
		}

		return rest_ensure_response( self::item( get_post( $post->ID ) ) );
	}

	public static function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		wp_trash_post( $post->ID );

		return rest_ensure_response( [ 'deleted' => true ] );
	}

	/**
	 * Status and mileage only: lets the workshop keep the fleet up to date
	 * without the right to edit prices or specs.
	 */
	public static function update_operational( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$status = $request->get_param( 'status' );

		if ( null !== $status ) {
			if ( ! in_array( $status, Fleet::STATUSES, true ) ) {
				return new \WP_Error( 'drivebook_invalid_status', __( 'Invalid vehicle status.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
			}

			update_post_meta( $post->ID, Fleet::META_STATUS, $status );
		}

		$mileage = $request->get_param( 'mileage' );

		if ( null !== $mileage && '' !== $mileage ) {
			update_post_meta( $post->ID, Fleet::META_MILEAGE, absint( (string) $mileage ) );
		}

		return rest_ensure_response( self::item( get_post( $post->ID ) ) );
	}

	public static function history( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = self::find( (int) $request['id'] );

		if ( ! $post ) {
			return new \WP_Error( 'drivebook_not_found', __( 'Vehicle not found.', 'crisconnect-car-rental-booking' ), [ 'status' => 404 ] );
		}

		$events = Fleet::history( $post->ID );

		if ( ! current_user_can( Capabilities::BOOKINGS ) ) {
			// Staff without customer access see that the car was rented, not by whom.
			foreach ( $events as &$event ) {
				if ( 'booking' === $event['kind'] ) {
					$event['title'] = '';
				}
			}
			unset( $event );
		}

		return rest_ensure_response( $events );
	}

	public static function categories(): \WP_REST_Response {
		$terms = get_terms(
			[
				'taxonomy'   => Taxonomies::CATEGORY,
				'hide_empty' => false,
			]
		);

		if ( is_wp_error( $terms ) ) {
			$terms = [];
		}

		return rest_ensure_response(
			array_values(
				array_map(
					static fn( \WP_Term $term ): array => [
						'id'   => $term->term_id,
						'name' => $term->name,
					],
					$terms
				)
			)
		);
	}

	public static function create_category( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );

		if ( '' === $name ) {
			return new \WP_Error(
				'drivebook_missing_name',
				__( 'Category name is required.', 'crisconnect-car-rental-booking' ),
				[ 'status' => 400 ]
			);
		}

		$result = wp_insert_term( $name, Taxonomies::CATEGORY );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$term = get_term( $result['term_id'] );

		return rest_ensure_response(
			[
				'id'   => $term->term_id,
				'name' => $term->name,
			]
		);
	}

	private static function find( int $id ): ?\WP_Post {
		$post = get_post( $id );

		return $post && Vehicle::POST_TYPE === $post->post_type && 'trash' !== $post->post_status ? $post : null;
	}

	private static function item( \WP_Post $post ): array {
		$meta = [];

		foreach ( array_keys( self::META_TYPES ) as $key ) {
			if ( in_array( $key, self::FINANCE_META, true ) && ! current_user_can( Capabilities::FINANCE ) ) {
				continue;
			}

			$meta[ $key ] = (string) get_post_meta( $post->ID, "_drivebook_{$key}", true );
		}

		$meta['vehicle_status'] = Fleet::status( $post->ID );

		$terms = get_the_terms( $post->ID, Taxonomies::CATEGORY );

		return [
			'id'         => $post->ID,
			'name'       => $post->post_title,
			'status'     => $post->post_status,
			'meta'       => $meta,
			'categories' => is_array( $terms )
				? array_values(
					array_map(
						static fn( \WP_Term $term ): array => [
							'id'   => $term->term_id,
							'name' => $term->name,
						],
						$terms
					)
				)
				: [],
			'thumbnail'    => get_the_post_thumbnail_url( $post->ID, 'medium' ) ?: null,
			'thumbnail_id' => (int) get_post_thumbnail_id( $post->ID ) ?: null,
			'gallery'      => array_values(
				array_filter(
					array_map(
						static fn( int $id ): ?array => ( $thumb = wp_get_attachment_image_url( $id, 'thumbnail' ) )
							? [ 'id' => $id, 'thumb' => $thumb ]
							: null,
						Fleet::gallery_ids( $post->ID )
					)
				)
			),
			'alerts'       => Fleet::alerts( $post->ID ),
		];
	}

	/** Refuses prices by duration it cannot read, instead of silently dropping them. */
	private static function invalid_meta( array $meta ): ?\WP_Error {
		$raw   = is_scalar( $meta['rate_tiers'] ?? '' ) ? trim( (string) ( $meta['rate_tiers'] ?? '' ) ) : '';
		$parts = preg_split( '/[;\s]+|,(?=\s*\d+\s*:)/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: [];

		if ( count( Pricing::tiers( $raw ) ) !== count( $parts ) ) {
			return new \WP_Error( 'drivebook_invalid_rate_tiers', __( 'Price by duration: write "from days:price per day", for example 4:45, 8:40 (2 days or more, each number of days once).', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		return null;
	}

	private static function save_meta( int $post_id, array $meta ): void {
		foreach ( self::META_TYPES as $key => $type ) {
			if ( ! array_key_exists( $key, $meta ) ) {
				continue;
			}

			if ( in_array( $key, self::FINANCE_META, true ) && ! current_user_can( Capabilities::FINANCE ) ) {
				continue;
			}

			$raw = is_scalar( $meta[ $key ] ) ? trim( (string) $meta[ $key ] ) : '';

			$value = match ( $type ) {
				'number' => '' === $raw ? '' : (string) absint( $raw ),
				'price'  => '' === $raw ? '' : number_format( max( 0, (float) $raw ), 2, '.', '' ),
				'select' => in_array( $raw, self::SELECT_OPTIONS[ $key ], true ) ? $raw : '',
				'date'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : '',
				'longtext' => sanitize_textarea_field( is_scalar( $meta[ $key ] ) ? (string) $meta[ $key ] : '' ),
				'tiers'  => implode( ', ', array_map( static fn( int $days, float $rate ): string => $days . ':' . number_format( $rate, 2, '.', '' ), array_keys( Pricing::tiers( $raw ) ), Pricing::tiers( $raw ) ) ),
				default  => sanitize_text_field( $raw ),
			};

			if ( '' === $value ) {
				delete_post_meta( $post_id, "_drivebook_{$key}" );
			} else {
				update_post_meta( $post_id, "_drivebook_{$key}", $value );
			}
		}
	}

	/**
	 * Sets/clears the featured image. Null = param absent, leave untouched;
	 * 0 = remove; positive int = attach if it is a real image attachment.
	 */
	private static function save_thumbnail( int $post_id, mixed $thumbnail_id ): void {
		if ( null === $thumbnail_id ) {
			return;
		}

		$attachment_id = (int) $thumbnail_id;

		if ( $attachment_id <= 0 ) {
			delete_post_thumbnail( $post_id );
			return;
		}

		$attachment = get_post( $attachment_id );

		if (
			$attachment
			&& 'attachment' === $attachment->post_type
			&& str_starts_with( (string) $attachment->post_mime_type, 'image/' )
		) {
			set_post_thumbnail( $post_id, $attachment_id );
		}
	}

	private static function save_categories( int $post_id, mixed $categories ): void {
		if ( ! is_array( $categories ) ) {
			return;
		}

		wp_set_object_terms( $post_id, array_map( 'absint', $categories ), Taxonomies::CATEGORY );
	}
}
