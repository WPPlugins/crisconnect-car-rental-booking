<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * PSR-4 style autoloader mapping the DriveBook namespace to /includes.
 */
final class Autoloader {

	/** @var string[] Directories searched for DriveBook classes. */
	private static array $roots = [];

	public static function register(): void {
		self::$roots[] = DRIVEBOOK_PATH . 'includes/';
		spl_autoload_register( [ self::class, 'autoload' ] );
	}

	/** Lets an add-on (DriveBook Pro) ship more classes of the DriveBook namespace. */
	public static function add_root( string $dir ): void {
		self::$roots[] = trailingslashit( $dir );
	}

	private static function autoload( string $class ): void {
		if ( ! str_starts_with( $class, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$relative = substr( $class, strlen( __NAMESPACE__ ) + 1 );
		$file     = str_replace( '\\', '/', $relative ) . '.php';

		foreach ( self::$roots as $root ) {
			if ( is_readable( $root . $file ) ) {
				require $root . $file;
				return;
			}
		}
	}
}
