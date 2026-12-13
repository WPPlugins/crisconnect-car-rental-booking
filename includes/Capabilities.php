<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * DriveBook capabilities and team roles.
 *
 * Every REST route checks one of these capabilities instead of generic
 * WordPress ones, so a site owner can give staff access to the rental
 * operation without making them WordPress editors or administrators.
 * DriveBook roles only carry `read` plus DriveBook capabilities.
 */
final class Capabilities {

	/** Bump to re-sync roles on existing installs. */
	private const VERSION        = '3'; // 3: role names say Car Rental instead of DriveBook
	private const VERSION_OPTION = 'drivebook_caps_version';

	public const ACCESS      = 'drivebook_access';
	public const BOOKINGS    = 'drivebook_bookings';
	public const DELIVERIES  = 'drivebook_deliveries';
	public const FLEET       = 'drivebook_fleet';
	public const MAINTENANCE = 'drivebook_maintenance';
	public const FINANCE     = 'drivebook_finance';
	public const SETTINGS    = 'drivebook_settings';
	public const TEAM        = 'drivebook_team';

	public const ALL = [ self::ACCESS, self::BOOKINGS, self::DELIVERIES, self::FLEET, self::MAINTENANCE, self::FINANCE, self::SETTINGS, self::TEAM ];

	/**
	 * @return array<string, array{label: string, caps: string[]}>
	 */
	public static function roles(): array {
		return [
			'drivebook_manager'  => [
				'label' => __( 'Car Rental Manager', 'crisconnect-car-rental-booking' ),
				'caps'  => self::ALL,
			],
			'drivebook_desk'     => [
				'label' => __( 'Car Rental Front desk', 'crisconnect-car-rental-booking' ),
				'caps'  => [ self::ACCESS, self::BOOKINGS, self::DELIVERIES ],
			],
			'drivebook_workshop' => [
				'label' => __( 'Car Rental Workshop', 'crisconnect-car-rental-booking' ),
				'caps'  => [ self::ACCESS, self::MAINTENANCE ],
			],
			'drivebook_driver'   => [
				'label' => __( 'Car Rental Driver', 'crisconnect-car-rental-booking' ),
				'caps'  => [ self::ACCESS, self::DELIVERIES ],
			],
		];
	}

	/**
	 * Human labels for the permissions matrix in the Team view.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return [
			self::ACCESS      => __( 'Open CrisConnect Car Rental, view fleet, calendar and bookings', 'crisconnect-car-rental-booking' ),
			self::BOOKINGS    => __( 'Create and edit bookings, customers and drivers', 'crisconnect-car-rental-booking' ),
			self::DELIVERIES  => __( 'Deliver and collect vehicles (sees the customer name, phone and place)', 'crisconnect-car-rental-booking' ),
			self::FLEET       => __( 'Add, edit and remove vehicles', 'crisconnect-car-rental-booking' ),
			self::MAINTENANCE => __( 'Vehicle status, maintenance, repairs and damages', 'crisconnect-car-rental-booking' ),
			self::FINANCE     => __( 'Revenue, costs, reports and invoicing', 'crisconnect-car-rental-booking' ),
			self::SETTINGS    => __( 'Prices, taxes, locations, extras and settings', 'crisconnect-car-rental-booking' ),
			self::TEAM        => __( 'Manage team members and their profiles', 'crisconnect-car-rental-booking' ),
		];
	}

	public static function maybe_install(): void {
		if ( get_option( self::VERSION_OPTION ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		foreach ( self::roles() as $slug => $role ) {
			remove_role( $slug );
			add_role( $slug, $role['label'], array_fill_keys( array_merge( [ 'read' ], $role['caps'] ), true ) );
		}

		$admin = get_role( 'administrator' );

		if ( $admin ) {
			foreach ( self::ALL as $cap ) {
				$admin->add_cap( $cap );
			}
		}

		update_option( self::VERSION_OPTION, self::VERSION );
	}

	public static function uninstall(): void {
		foreach ( array_keys( self::roles() ) as $slug ) {
			remove_role( $slug );
		}

		$admin = get_role( 'administrator' );

		if ( $admin ) {
			foreach ( self::ALL as $cap ) {
				$admin->remove_cap( $cap );
			}
		}

		delete_option( self::VERSION_OPTION );
	}

	/** permission_callback factory: `Capabilities::check( Capabilities::FLEET )`. */
	public static function check( string $cap ): \Closure {
		return static fn(): bool => current_user_can( $cap );
	}

	/**
	 * Capabilities of the current user, for the admin app UI.
	 *
	 * @return array<string, bool>
	 */
	public static function current(): array {
		$caps = [];

		foreach ( self::ALL as $cap ) {
			$caps[ $cap ] = current_user_can( $cap );
		}

		return $caps;
	}
}
