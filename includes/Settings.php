<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the plugin options.
 */
final class Settings {

	public const CURRENCIES = [
		'EUR' => '€',
		'USD' => '$',
		'GBP' => '£',
		'CHF' => 'CHF',
		'BRL' => 'R$',
	];

	public static function currency(): string {
		$currency = (string) get_option( 'drivebook_currency', 'EUR' );

		return isset( self::CURRENCIES[ $currency ] ) ? $currency : 'EUR';
	}

	public static function currency_symbol(): string {
		return self::CURRENCIES[ self::currency() ];
	}

	/** Notification recipient; falls back to the site admin email. */
	public static function notify_email(): string {
		$email = (string) get_option( 'drivebook_notify_email', '' );

		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	public static function remove_data_on_uninstall(): bool {
		return (bool) get_option( 'drivebook_remove_data_on_uninstall' );
	}

	/**
	 * Company details printed on contracts (and later invoices).
	 *
	 * @return array{name: string, nif: string, address: string, phone: string, email: string, logo_id: int, logo_url: string}
	 */
	public static function company(): array {
		$company = (array) get_option( 'drivebook_company', [] );
		$logo_id = (int) ( $company['logo_id'] ?? 0 );
		$logo_id = $logo_id && wp_attachment_is_image( $logo_id ) ? $logo_id : 0;
		$stamp   = (int) ( $company['stamp_id'] ?? 0 );
		$stamp   = $stamp && wp_attachment_is_image( $stamp ) ? $stamp : 0;

		return [
			'name'    => (string) ( $company['name'] ?? get_bloginfo( 'name' ) ),
			'nif'     => (string) ( $company['nif'] ?? '' ),
			'address' => (string) ( $company['address'] ?? '' ),
			'phone'   => (string) ( $company['phone'] ?? '' ),
			'email'   => (string) ( $company['email'] ?? get_option( 'admin_email' ) ),
			'logo_id' => $logo_id,
			'logo_url' => $logo_id ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '',
			'stamp_id' => $stamp,
			'stamp_url' => $stamp ? (string) wp_get_attachment_image_url( $stamp, 'medium' ) : '',
		];
	}

	/**
	 * Company logo as JPEG bytes for the PDF writer (which only embeds
	 * JPEG): any image format, flattened on white and at most 600px wide.
	 */
	public static function logo_jpeg( int $attachment_id ): ?string {
		$path = $attachment_id ? get_attached_file( $attachment_id ) : '';

		if ( ! $path || ! is_readable( $path ) || ! function_exists( 'imagecreatefromstring' ) ) {
			return null;
		}

		$source = @imagecreatefromstring( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! $source ) {
			return null;
		}

		$w      = imagesx( $source );
		$h      = imagesy( $source );
		$scale  = min( 1, 600 / max( 1, $w ) );
		$nw     = max( 1, (int) round( $w * $scale ) );
		$nh     = max( 1, (int) round( $h * $scale ) );
		$canvas = imagecreatetruecolor( $nw, $nh );

		imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 255, 255, 255 ) );
		imagecopyresampled( $canvas, $source, 0, 0, 0, 0, $nw, $nh, $w, $h );

		ob_start();
		imagejpeg( $canvas, null, 88 );
		$bytes = (string) ob_get_clean();

		imagedestroy( $source );
		imagedestroy( $canvas );

		return '' !== $bytes ? $bytes : null;
	}

	/**
	 * Public page holding the [crisconnect_car_rental] booking form: the page set
	 * in drivebook_booking_page, else the first published page using the
	 * shortcode, else the home page.
	 */
	public static function booking_page_url(): string {
		$page_id = Services\Setup::booking_page_id();

		$url = $page_id ? (string) get_permalink( $page_id ) : home_url( '/' );

		/**
		 * Filters the public booking page URL (used in partner links).
		 *
		 * @param string $url Booking page URL.
		 */
		return (string) apply_filters( 'drivebook_booking_page_url', $url );
	}

	public static function contract_prefix(): string {
		$prefix = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) get_option( 'drivebook_contract_prefix', 'CT' ) ) );

		return '' !== $prefix ? $prefix : 'CT';
	}

	/**
	 * Contract terms in the language in effect (see I18n::for_booking): the
	 * English or French text for those customers, else the main text; the
	 * built-in terms, translated, when none was written.
	 */
	public static function contract_terms(): string {
		$language = I18n::language( I18n::current_locale() );
		$terms    = in_array( $language, [ 'en', 'fr' ], true ) ? trim( (string) get_option( 'drivebook_contract_terms_' . $language, '' ) ) : '';
		$terms    = '' !== $terms ? $terms : trim( (string) get_option( 'drivebook_contract_terms', '' ) );

		return '' !== $terms ? $terms : self::default_terms();
	}

	public static function default_terms(): string {
		return implode(
			"\n\n",
			[
				__( '1. Object. The lessor rents the vehicle identified in this contract to the lessee for the period, price and conditions stated herein.', 'crisconnect-car-rental-booking' ),
				__( '2. Drivers. Only the drivers identified in this contract, holding a valid driving licence, may drive the vehicle.', 'crisconnect-car-rental-booking' ),
				__( '3. Use. The vehicle must be used with care, in accordance with the Highway Code, and may not be used for paid transport of passengers or goods, races, towing or off-road driving, nor taken abroad without written authorisation.', 'crisconnect-car-rental-booking' ),
				__( '4. Fuel and mileage. The vehicle must be returned with the same fuel level as at pickup; missing fuel will be charged. Mileage at pickup and return is recorded in this contract.', 'crisconnect-car-rental-booking' ),
				__( '5. Return. The vehicle must be returned at the agreed date, time and place. Late returns may be charged as additional rental days.', 'crisconnect-car-rental-booking' ),
				__( '6. Damages and fines. The lessee is responsible for damages caused during the rental, within the limits of the cover purchased, and for traffic fines, tolls and parking charges incurred during the rental period.', 'crisconnect-car-rental-booking' ),
				__( '7. Deposit. The deposit stated in this contract guarantees the obligations of the lessee and is returned after the vehicle is checked at return.', 'crisconnect-car-rental-booking' ),
				__( '8. Accidents and theft. Any accident, theft or breakdown must be reported immediately to the lessor and, where applicable, to the authorities.', 'crisconnect-car-rental-booking' ),
				__( '9. Personal data. Personal data is processed only for the management of this contract and legal obligations, in accordance with the GDPR.', 'crisconnect-car-rental-booking' ),
			]
		);
	}

	/** Price of each missing eighth of a tank at return (0 = fuel is not charged). */
	public static function fuel_eighth_price(): float {
		return max( 0.0, (float) get_option( 'drivebook_fuel_eighth_price', 0 ) );
	}

	/** Fixed fee charged when a vehicle comes back with any fuel missing (0 = use the price per eighth). */
	public static function fuel_flat_fee(): float {
		return max( 0.0, (float) get_option( 'drivebook_fuel_flat_fee', 0 ) );
	}

	/** Whether a collected vehicle waits for washing before it is available again. */
	public static function wash_after_return(): bool {
		return '1' === (string) get_option( 'drivebook_wash_after_return', '1' );
	}

	/**
	 * Customer fields the public booking form can ask for, in display order.
	 * Keys are Customers::FIELDS; name and email are always required.
	 *
	 * @return array<string, array{label: string, type: string, default: string}>
	 */
	public static function booking_form_fields(): array {
		return [
			'phone'              => [ 'label' => __( 'Phone', 'crisconnect-car-rental-booking' ), 'type' => 'tel', 'default' => 'optional' ],
			'nif'                => [ 'label' => __( 'Tax ID (for the invoice)', 'crisconnect-car-rental-booking' ), 'type' => 'text', 'default' => 'optional' ],
			'birth_date'         => [ 'label' => __( 'Date of birth', 'crisconnect-car-rental-booking' ), 'type' => 'date', 'default' => 'off' ],
			'address'            => [ 'label' => __( 'Address (street, postcode, city)', 'crisconnect-car-rental-booking' ), 'type' => 'text', 'default' => 'off' ],
			'country'            => [ 'label' => __( 'Country', 'crisconnect-car-rental-booking' ), 'type' => 'text', 'default' => 'off' ],
			'id_document'        => [ 'label' => __( 'ID card or passport number', 'crisconnect-car-rental-booking' ), 'type' => 'text', 'default' => 'off' ],
			'id_document_expiry' => [ 'label' => __( 'ID document expiry date', 'crisconnect-car-rental-booking' ), 'type' => 'date', 'default' => 'off' ],
			'id_document_issuer' => [ 'label' => __( 'ID document place of issue', 'crisconnect-car-rental-booking' ), 'type' => 'text', 'default' => 'off' ],
			'license_number'     => [ 'label' => __( 'Driving licence number', 'crisconnect-car-rental-booking' ), 'type' => 'text', 'default' => 'off' ],
			'license_issue_date' => [ 'label' => __( 'Driving licence issue date', 'crisconnect-car-rental-booking' ), 'type' => 'date', 'default' => 'off' ],
			'license_expiry'     => [ 'label' => __( 'Driving licence expiry date', 'crisconnect-car-rental-booking' ), 'type' => 'date', 'default' => 'off' ],
		];
	}

	/**
	 * What the public booking form asks for: each field off, optional or required,
	 * and whether the customer must accept the terms (shown from a chosen page).
	 *
	 * and the button colour of the public forms ('' = the plugin's blue).
	 *
	 * @return array{fields: array<string, string>, terms: bool, terms_page: int, accent: string}
	 */
	public static function booking_form(): array {
		$saved  = (array) get_option( 'drivebook_booking_form', [] );
		$fields = [];

		foreach ( self::booking_form_fields() as $key => $def ) {
			$mode           = (string) ( $saved['fields'][ $key ] ?? $def['default'] );
			$fields[ $key ] = in_array( $mode, [ 'off', 'optional', 'required' ], true ) ? $mode : $def['default'];
		}

		$page = (int) ( $saved['terms_page'] ?? 0 );

		return [
			'fields'     => $fields,
			'terms'      => ! empty( $saved['terms'] ),
			'terms_page' => $page > 0 && 'publish' === get_post_status( $page ) ? $page : 0,
			'accent'     => (string) sanitize_hex_color( (string) ( $saved['accent'] ?? '' ) ),
		];
	}

	/** Whether listed prices already include the default tax (EU-style). */
	public static function prices_include_tax(): bool {
		return '1' === (string) get_option( 'drivebook_prices_include_tax', '1' );
	}
}
