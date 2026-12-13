<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * Which modules are available. The free plugin ships the core (fleet,
 * bookings, calendar, pricing, booking form, customers, emails); the
 * DriveBook Pro add-on brings the classes of the other modules. A module
 * is on when its code is present: nothing is locked inside this plugin.
 */
final class Features {

	/** Module → class that only exists when the module's code is installed. */
	private const MODULES = [
		'contracts'   => Services\Contracts::class,
		'documents'   => Services\Documents::class,
		'damages'     => Services\Damages::class,
		'maintenance' => Services\Maintenance::class,
		'operations'  => Services\Operations::class,
		'team'        => Api\TeamController::class,
		'reports'     => Services\Reports::class,
		'partners'    => Services\Partners::class,
		'invoicing'   => Services\Invoicing::class,
		'payments'    => Services\Payments::class,
		'coupons'     => Services\Coupons::class,
		'ical'        => Services\Ical::class,
	];

	/** @var array<string, bool> */
	private static array $cache = [];

	public static function has( string $module ): bool {
		if ( ! isset( self::$cache[ $module ] ) ) {
			$class = self::MODULES[ $module ] ?? '';

			/**
			 * Filters whether a module is active (its code must be installed).
			 *
			 * @param bool   $active Whether the module's code is present.
			 * @param string $module Module slug.
			 */
			self::$cache[ $module ] = '' !== $class && class_exists( $class ) && (bool) apply_filters( 'drivebook_feature_active', true, $module );
		}

		return self::$cache[ $module ];
	}

	/** Whether any Pro module is installed. */
	public static function pro(): bool {
		foreach ( array_keys( self::MODULES ) as $module ) {
			if ( self::has( $module ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return array<string, bool> Module slug → active, for the admin app. */
	public static function all(): array {
		$out = [];

		foreach ( array_keys( self::MODULES ) as $module ) {
			$out[ $module ] = self::has( $module );
		}

		return $out;
	}
}
