<?php
declare( strict_types=1 );

namespace DriveBook\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Public shortcodes. [crisconnect_car_rental] (old: [drivebook_search]) renders the date search →
 * available vehicles → booking request flow.
 *
 * Theme override: copy public/templates/search.php to
 * {theme}/drivebook/search.php.
 */
final class Shortcodes {

	public function register_hooks(): void {
		add_shortcode( 'crisconnect_car_rental', [ $this, 'render_search' ] );
		add_shortcode( 'drivebook_search', [ $this, 'render_search' ] ); // pages created before 0.2.23
		add_action( 'wp_enqueue_scripts', [ $this, 'register_assets' ] );
	}

	public function register_assets(): void {
		$css_ver = (string) ( filemtime( DRIVEBOOK_PATH . 'public/css/booking.css' ) ?: DRIVEBOOK_VERSION );
		$js_ver  = (string) ( filemtime( DRIVEBOOK_PATH . 'public/js/booking.js' ) ?: DRIVEBOOK_VERSION );

		wp_register_style( 'drivebook-public', DRIVEBOOK_URL . 'public/css/booking.css', [], $css_ver );
		wp_register_script( 'drivebook-public', DRIVEBOOK_URL . 'public/js/booking.js', [], $js_ver, true );
	}

	public function render_search(): string {
		// Block themes render content before wp_enqueue_scripts fires;
		// register here too so wp_localize_script has a handle to attach to.
		$this->register_assets();

		wp_enqueue_style( 'drivebook-public' );
		$accent = \DriveBook\Settings::booking_form()['accent'];
		if ( '' !== $accent && ! str_contains( implode( '', (array) wp_styles()->get_data( 'drivebook-public', 'after' ) ), '--dbk-accent' ) ) {
			wp_add_inline_style( 'drivebook-public', '.dbk-search{--dbk-accent:' . $accent . '}' );
		}
		wp_enqueue_script( 'drivebook-public' );

		wp_localize_script(
			'drivebook-public',
			'DriveBookPublic',
			[
				'rest'     => esc_url_raw( rest_url( 'drivebook/v1/' ) ),
				'currency' => \DriveBook\Settings::currency_symbol(),
				'partners' => \DriveBook\Features::has( 'partners' ) && (bool) \DriveBook\Services\Partners::all( true ),
				'coupons'  => \DriveBook\Features::has( 'coupons' ) && (bool) array_filter( \DriveBook\Services\Coupons::all(), static fn( array $c ): bool => $c['active'] ),
				'form'     => self::form(),
				'i18n'     => self::strings(),
			]
		);

		$template = locate_template( 'drivebook/search.php' );

		if ( ! $template ) {
			$template = DRIVEBOOK_PATH . 'public/templates/search.php';
		}

		ob_start();
		require $template;

		return (string) ob_get_clean();
	}

	/** Customer fields the booking form asks for (Settings → Booking form), in order. */
	private static function form(): array {
		$form = \DriveBook\Settings::booking_form();
		$defs = \DriveBook\Settings::booking_form_fields();

		return [
			'fields'    => array_values(
				array_map(
					static fn( string $key ): array => [ 'key' => $key, 'label' => $defs[ $key ]['label'], 'type' => $defs[ $key ]['type'], 'required' => 'required' === $form['fields'][ $key ] ],
					array_keys( array_filter( $form['fields'], static fn( string $mode ): bool => 'off' !== $mode ) )
				)
			),
			'terms'     => $form['terms'],
			'terms_url' => $form['terms_page'] ? (string) get_permalink( $form['terms_page'] ) : '',
		];
	}

	/**
	 * @return array<string, string>
	 */
	private static function strings(): array {
		return [
			'searching'    => __( 'Searching available vehicles…', 'crisconnect-car-rental-booking' ),
			'noVehicles'   => __( 'No vehicles available for these dates. Try a different period.', 'crisconnect-car-rental-booking' ),
			'days'         => __( 'days', 'crisconnect-car-rental-booking' ),
			'day'          => __( 'day', 'crisconnect-car-rental-booking' ),
			'seats'        => __( 'seats', 'crisconnect-car-rental-booking' ),
			'doors'        => __( 'doors', 'crisconnect-car-rental-booking' ),
			'manual'       => __( 'Manual', 'crisconnect-car-rental-booking' ),
			'automatic'    => __( 'Automatic', 'crisconnect-car-rental-booking' ),
			'petrol'       => __( 'Petrol', 'crisconnect-car-rental-booking' ),
			'diesel'       => __( 'Diesel', 'crisconnect-car-rental-booking' ),
			'hybrid'       => __( 'Hybrid', 'crisconnect-car-rental-booking' ),
			'electric'     => __( 'Electric', 'crisconnect-car-rental-booking' ),
			'book'         => __( 'Book this vehicle', 'crisconnect-car-rental-booking' ),
			'back'         => __( 'Back to results', 'crisconnect-car-rental-booking' ),
			'bookingFor'   => __( 'Booking request:', 'crisconnect-car-rental-booking' ),
			'name'         => __( 'Name', 'crisconnect-car-rental-booking' ),
			'email'        => __( 'Email', 'crisconnect-car-rental-booking' ),
			'phone'        => __( 'Phone', 'crisconnect-car-rental-booking' ),
			'notes'        => __( 'Notes (requests…)', 'crisconnect-car-rental-booking' ),
			'flight'       => __( 'Arrival flight number (optional)', 'crisconnect-car-rental-booking' ),
			'pickupAddress' => __( 'Hotel or address where we deliver the car', 'crisconnect-car-rental-booking' ),
			'returnAddress' => __( 'Hotel or address where we collect the car', 'crisconnect-car-rental-booking' ),
			'driverDetails' => __( 'Driver details', 'crisconnect-car-rental-booking' ),
			'acceptTerms'  => __( 'I have read and accept the terms and conditions', 'crisconnect-car-rental-booking' ),
			'readTerms'    => __( 'Read the terms', 'crisconnect-car-rental-booking' ),
			'submit'       => __( 'Send booking request', 'crisconnect-car-rental-booking' ),
			'successTitle' => __( 'Request received!', 'crisconnect-car-rental-booking' ),
			'successText'  => __( 'We sent you a confirmation email and will get back to you shortly.', 'crisconnect-car-rental-booking' ),
			'oneWay'       => __( 'one-way', 'crisconnect-car-rental-booking' ),
			'extras'       => __( 'Extras', 'crisconnect-car-rental-booking' ),
			'included'     => __( 'included', 'crisconnect-car-rental-booking' ),
			'fare'         => __( 'Fare', 'crisconnect-car-rental-booking' ),
			'noFare'       => __( 'No extra cover', 'crisconnect-car-rental-booking' ),
			'nif'          => __( 'Tax ID (optional, for the invoice)', 'crisconnect-car-rental-booking' ),
			'deposit'      => __( 'Deposit', 'crisconnect-car-rental-booking' ),
			'redirectingToPay'      => __( 'Booking registered. Taking you to the secure payment page…', 'crisconnect-car-rental-booking' ),
			'checkingPayment'       => __( 'Confirming your payment…', 'crisconnect-car-rental-booking' ),
			'paymentOkTitle'        => __( 'Payment received!', 'crisconnect-car-rental-booking' ),
			'paymentOkText'         => __( 'Thank you. Your booking is paid and we sent you an email with the details.', 'crisconnect-car-rental-booking' ),
			'paymentPendingTitle'   => __( 'Payment not confirmed yet', 'crisconnect-car-rental-booking' ),
			'paymentPendingText'    => __( 'Your booking is registered. If you completed the payment, you will get an email as soon as it is confirmed.', 'crisconnect-car-rental-booking' ),
			'paymentCancelledTitle' => __( 'Payment not completed', 'crisconnect-car-rental-booking' ),
			'paymentCancelledText'  => __( 'Your booking request is registered, but it was not paid. We will contact you, or you can pay later.', 'crisconnect-car-rental-booking' ),
			'couponCode'   => __( 'Discount coupon (optional)', 'crisconnect-car-rental-booking' ),
			'couponApplied' => __( 'Coupon applied:', 'crisconnect-car-rental-booking' ),
			'partnerCode'  => __( 'Partner code (optional)', 'crisconnect-car-rental-booking' ),
			'partnerOk'    => __( 'Code applied:', 'crisconnect-car-rental-booking' ),
			'partnerBad'   => __( 'Code not recognised. You can still send the request.', 'crisconnect-car-rental-booking' ),
		];
	}
}
