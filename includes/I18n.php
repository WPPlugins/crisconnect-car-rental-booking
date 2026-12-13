<?php
declare( strict_types=1 );

namespace DriveBook;

use DriveBook\PostTypes\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the plugin text domain, and runs customer-facing output (emails,
 * contract, signing page) in the customer's language.
 */
final class I18n {

	/** Customer languages: code → WordPress locale. */
	public const LANGUAGES = [
		'pt' => 'pt_PT',
		'en' => 'en_US',
		'fr' => 'fr_FR',
	];

	/** Locale forced by in()/scope() when WordPress itself could not switch (language pack not installed). */
	private static ?string $forced = null;

	/**
	 * Loads DriveBook's own translation when one ships with the plugins (DriveBook Pro
	 * carries pt_PT and fr_FR). From WordPress.org, WordPress loads the language pack by itself.
	 */
	public static function load(): void {
		$locale = determine_locale();
		$mo     = self::mo( $locale );

		if ( '' !== $mo ) {
			load_textdomain( 'crisconnect-car-rental-booking', $mo, $locale );
		}
	}

	/** DriveBook's own .mo for a locale: in this plugin (development copy) or in DriveBook Pro; '' when none. */
	private static function mo( string $locale ): string {
		foreach ( array_filter( [ DRIVEBOOK_PATH, defined( 'DRIVEBOOK_PRO_PATH' ) ? DRIVEBOOK_PRO_PATH : '' ] ) as $dir ) {
			$file = $dir . 'languages/crisconnect-car-rental-booking-' . $locale . '.mo';
			if ( is_readable( $file ) ) {
				return $file;
			}
		}

		return '';
	}

	/** "pt" / "fr" for Portuguese / French input ("pt-PT", "fr_BE", "Français"), "en" for anything else. */
	public static function language( string $value ): string {
		$value = strtolower( trim( $value ) );

		foreach ( [ 'pt', 'fr' ] as $code ) {
			if ( str_starts_with( $value, $code ) ) {
				return $code;
			}
		}

		return 'en';
	}

	/**
	 * Language for a customer's country (ISO code or name in PT/EN/FR): French for France,
	 * Portuguese for Portugal and Brazil, English for every other country. Null when unknown.
	 */
	public static function language_for_country( string $country ): ?string {
		$c = strtolower( remove_accents( trim( $country ) ) );

		if ( '' === $c || '0' === $c ) {
			return null;
		}

		return match ( true ) {
			in_array( $c, [ 'fr', 'fra', 'france', 'franca', 'franca (france)' ], true ) => 'fr',
			in_array( $c, [ 'pt', 'prt', 'portugal', 'br', 'bra', 'brasil', 'brazil', 'bresil' ], true ) => 'pt',
			default => 'en',
		};
	}

	/**
	 * The customer's language for a booking: the one saved on it, else from the
	 * customer's country, else the site language.
	 */
	public static function booking_language( int $booking_id ): string {
		$saved = (string) get_post_meta( $booking_id, Booking::META_LANGUAGE, true );

		if ( isset( self::LANGUAGES[ $saved ] ) ) {
			return $saved;
		}

		$customer = Services\Customers::find( (int) get_post_meta( $booking_id, Booking::META_CUSTOMER_ID, true ) );

		return self::language_for_country( (string) ( $customer['country'] ?? '' ) ) ?? self::language( get_locale() );
	}

	/** Locale in effect now, following switch_to_locale() and in()/scope(). */
	public static function current_locale(): string {
		return self::$forced ?? ( is_locale_switched() ? get_locale() : determine_locale() );
	}

	/**
	 * Switches to a locale and returns how to switch back. When WordPress has
	 * no language pack for it (switch_to_locale refuses), only DriveBook's own
	 * translation is loaded, so customer texts still come out in that language.
	 */
	private static function enter( string $locale ): callable {
		if ( switch_to_locale( $locale ) ) {
			return static function (): void {
				restore_previous_locale();
			};
		}

		$mo = self::mo( $locale );

		if ( $locale === self::current_locale() || ( 'en_US' !== $locale && '' === $mo ) ) {
			return static function (): void {};
		}

		$previous     = self::$forced;
		self::$forced = $locale;
		$filter       = static fn(): string => $locale; // get_locale() (e.g. <html lang>) follows too.
		add_filter( 'locale', $filter, 99 );
		unload_textdomain( 'crisconnect-car-rental-booking', true );
		'en_US' !== $locale && load_textdomain( 'crisconnect-car-rental-booking', $mo, $locale );

		return static function () use ( $previous, $filter ): void {
			remove_filter( 'locale', $filter, 99 );
			self::$forced = $previous;
			unload_textdomain( 'crisconnect-car-rental-booking', true );
			if ( null === $previous ) {
				self::load();
			} elseif ( 'en_US' !== $previous ) {
				load_textdomain( 'crisconnect-car-rental-booking', self::mo( $previous ), $previous );
			}
		};
	}

	/** Runs $fn with a locale and switches back after. */
	public static function in( string $locale, callable $fn ): mixed {
		$leave = self::enter( $locale );

		try {
			return $fn();
		} finally {
			$leave();
		}
	}

	/**
	 * Switches to a booking's customer language until the returned object is
	 * released (end of the calling function, or unset()). Keep it in a variable.
	 */
	public static function scope( int $booking_id ): object {
		return new class( self::enter( self::LANGUAGES[ self::booking_language( $booking_id ) ] ) ) {
			/** @param callable $leave */
			public function __construct( private $leave ) {}

			public function __destruct() {
				( $this->leave )();
			}
		};
	}

	/** Runs $fn in the language of a booking's customer. */
	public static function for_booking( int $booking_id, callable $fn ): mixed {
		return self::in( self::LANGUAGES[ self::booking_language( $booking_id ) ], $fn );
	}
}
