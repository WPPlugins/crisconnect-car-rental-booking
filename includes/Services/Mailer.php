<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;
use DriveBook\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Every email DriveBook sends, rendered with the shared HTML layout
 * (Email): booking request, confirmation, cancellation, reminders before
 * pickup and return, contract signing and invoices.
 */
final class Mailer {

	public const CRON = 'drivebook_reminders';

	private const META_REMINDED_PICKUP = '_drivebook_reminded_pickup';
	private const META_REMINDED_RETURN = '_drivebook_reminded_return';

	public static function register_hooks(): void {
		add_action( 'drivebook_booking_created', [ self::class, 'booking_created' ], 10, 2 );
		add_action( 'updated_post_meta', [ self::class, 'on_status_change' ], 10, 4 );
		add_action( self::CRON, [ self::class, 'send_reminders' ] );

		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON );
		}
	}

	/* ---------- Booking request ---------- */

	/** Only bookings flagged with notify (public form) trigger these emails. */
	public static function booking_created( int $booking_id, array $data ): void {
		if ( empty( $data['notify'] ) ) {
			return;
		}

		$language = \DriveBook\I18n::scope( $booking_id ); // Customer's language for their email only.
		$company  = Settings::company()['name'];

		Email::send(
			(string) $data['customer_email'],
			/* translators: 1: booking ID, 2: site name. */
			sprintf( __( 'Booking request #%1$d received — %2$s', 'crisconnect-car-rental-booking' ), $booking_id, $company ),
			sprintf(
				\DriveBook\Features::has( 'payments' ) && Payments::online_enabled() // Same test as the public checkout.
					/* translators: 1: customer name, 2: booking details, 3: site name. */
					? __( "Hi %1\$s,\n\nWe received your booking request:\n\n%2\$s\n\nIt is confirmed as soon as the deposit is paid. If you have already paid, the confirmation is on its way.\n\n%3\$s", 'crisconnect-car-rental-booking' )
					/* translators: 1: customer name, 2: booking details, 3: site name. */
					: __( "Hi %1\$s,\n\nWe received your booking request:\n\n%2\$s\n\nWe will confirm it shortly.\n\n%3\$s", 'crisconnect-car-rental-booking' ),
				(string) $data['customer_name'],
				'[[details]]',
				$company
			),
			[ 'rows' => self::booking_rows( $booking_id ), 'booking_id' => $booking_id ]
		);

		unset( $language ); // Back to the site language for the staff notification.
		$rows = self::booking_rows( $booking_id );

		Email::send(
			Settings::notify_email(),
			/* translators: %d: booking ID. */
			sprintf( __( 'New booking request #%d', 'crisconnect-car-rental-booking' ), $booking_id ),
			'[[details]]',
			[
				'rows'   => [
					__( 'Customer', 'crisconnect-car-rental-booking' ) => (string) $data['customer_name'],
					__( 'Email', 'crisconnect-car-rental-booking' )    => (string) $data['customer_email'],
					__( 'Phone', 'crisconnect-car-rental-booking' )    => (string) $data['customer_phone'],
				] + $rows,
				'button' => [
					'label' => __( 'Open bookings', 'crisconnect-car-rental-booking' ),
					'url'   => admin_url( 'admin.php?page=drivebook#/bookings' ),
				],
			]
		);
	}

	/* ---------- Confirmation and cancellation ---------- */

	/**
	 * Emails the customer when staff confirm or cancel an existing booking.
	 * Bookings created directly as confirmed (at the desk) do not email.
	 */
	public static function on_status_change( int $meta_id, int $post_id, string $key, mixed $value ): void {
		if ( Booking::META_STATUS !== $key || ! in_array( $value, [ 'confirmed', 'cancelled' ], true ) || Booking::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}

		if ( Email::settings()[ $value ] ) {
			self::booking_status( $post_id, (string) $value );
		}
	}

	public static function booking_status( int $booking_id, string $status ): bool {
		$language = \DriveBook\I18n::scope( $booking_id ); // Customer's language until this function returns.
		$to      = (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_EMAIL, true );
		$name    = (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_NAME, true );
		$company = Settings::company()['name'];

		if ( 'confirmed' === $status ) {
			/* translators: 1: booking ID, 2: company name. */
			$subject = sprintf( __( 'Your booking #%1$d is confirmed — %2$s', 'crisconnect-car-rental-booking' ), $booking_id, $company );
			/* translators: 1: customer name, 2: company name. */
			$text = sprintf( __( "Hi %1\$s,\n\nGood news: your booking is confirmed.\n\n[[details]]\n\nPlease bring your driving licence and an identity document when you pick up the vehicle.\n\n%2\$s", 'crisconnect-car-rental-booking' ), $name, $company );
		} else {
			/* translators: 1: booking ID, 2: company name. */
			$subject = sprintf( __( 'Your booking #%1$d was cancelled — %2$s', 'crisconnect-car-rental-booking' ), $booking_id, $company );
			/* translators: 1: customer name, 2: company name. */
			$text = sprintf( __( "Hi %1\$s,\n\nYour booking was cancelled.\n\n[[details]]\n\nIf this is a mistake, please contact us.\n\n%2\$s", 'crisconnect-car-rental-booking' ), $name, $company );
		}

		return Email::send( $to, $subject, $text, [ 'rows' => self::booking_rows( $booking_id ), 'booking_id' => $booking_id ] );
	}

	/* ---------- Reminders ---------- */

	/** Hourly: pickup and return reminders, and unsigned contracts. */
	public static function send_reminders(): void {
		$settings = Email::settings();

		if ( $settings['pickup_reminder'] ) {
			foreach ( self::due( Booking::META_PICKUP, 'confirmed', $settings['pickup_hours'], self::META_REMINDED_PICKUP ) as $id ) {
				update_post_meta( $id, self::META_REMINDED_PICKUP, current_time( 'mysql' ) );
				self::reminder( $id, 'pickup' );
			}
		}

		if ( $settings['return_reminder'] ) {
			foreach ( self::due( Booking::META_RETURN, 'active', $settings['return_hours'], self::META_REMINDED_RETURN ) as $id ) {
				update_post_meta( $id, self::META_REMINDED_RETURN, current_time( 'mysql' ) );
				self::reminder( $id, 'return' );
			}
		}

		if ( $settings['contract_reminder'] && \DriveBook\Features::has( 'contracts' ) ) {
			foreach ( Contracts::unsigned_for_reminder() as $contract_id ) {
				Contracts::mark_reminded( $contract_id );
				self::contract_sign_request( $contract_id, true );
			}
		}
	}

	/**
	 * Bookings in $status whose date falls within the next $hours and
	 * that were not reminded yet.
	 *
	 * @return int[]
	 */
	private static function due( string $date_key, string $status, int $hours, string $flag ): array {
		$now = current_time( 'mysql' );

		return get_posts(
			[
				'post_type'   => Booking::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => 50,
				'fields'      => 'ids',
				'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[ 'key' => Booking::META_STATUS, 'value' => $status ],
					[ 'key' => $date_key, 'value' => [ $now, gmdate( 'Y-m-d H:i:s', strtotime( $now ) + $hours * HOUR_IN_SECONDS ) ], 'compare' => 'BETWEEN', 'type' => 'DATETIME' ],
					[ 'key' => $flag, 'compare' => 'NOT EXISTS' ],
				],
			]
		);
	}

	public static function reminder( int $booking_id, string $kind ): bool {
		$language = \DriveBook\I18n::scope( $booking_id ); // Customer's language until this function returns.
		$to       = (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_EMAIL, true );
		$name     = (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_NAME, true );
		$company  = Settings::company();
		$vehicle  = \DriveBook\Services\Fleet::title( (int) get_post_meta( $booking_id, Booking::META_VEHICLE, true ) );
		$is_pick  = 'pickup' === $kind;
		$when     = self::datetime( (string) get_post_meta( $booking_id, $is_pick ? Booking::META_PICKUP : Booking::META_RETURN, true ) );
		$location = Locations::find( (int) get_post_meta( $booking_id, $is_pick ? Booking::META_PICKUP_LOCATION : Booking::META_RETURN_LOCATION, true ) );

		$rows = array_filter(
			[
				__( 'Vehicle', 'crisconnect-car-rental-booking' )                                       => $vehicle,
				$is_pick ? __( 'Pickup', 'crisconnect-car-rental-booking' ) : __( 'Return', 'crisconnect-car-rental-booking' ) => $when,
				__( 'Location', 'crisconnect-car-rental-booking' )                                      => $location ? trim( $location['name'] . ( $location['address'] ? "\n" . $location['address'] : '' ) ) : '',
				__( 'Contact', 'crisconnect-car-rental-booking' )                                       => $company['phone'],
			]
		);

		if ( $is_pick ) {
			/* translators: 1: vehicle name, 2: company name. */
			$subject = sprintf( __( 'Reminder: pickup of your %1$s — %2$s', 'crisconnect-car-rental-booking' ), $vehicle, $company['name'] );
			/* translators: 1: customer name, 2: company name. */
			$text = sprintf( __( "Hi %1\$s,\n\nYour rental is about to start. Here are the details:\n\n[[details]]\n\nPlease bring your driving licence and an identity document.\n\nSee you soon,\n%2\$s", 'crisconnect-car-rental-booking' ), $name, $company['name'] );
		} else {
			/* translators: 1: vehicle name, 2: company name. */
			$subject = sprintf( __( 'Reminder: return of your %1$s — %2$s', 'crisconnect-car-rental-booking' ), $vehicle, $company['name'] );
			/* translators: 1: customer name, 2: company name. */
			$text = sprintf( __( "Hi %1\$s,\n\nYour rental is almost over. The vehicle is due back at:\n\n[[details]]\n\nIf you need more time, contact us before the return time.\n\nThank you,\n%2\$s", 'crisconnect-car-rental-booking' ), $name, $company['name'] );
		}

		return Email::send( $to, $subject, $text, [ 'rows' => $rows, 'booking_id' => $booking_id ] );
	}

	/* ---------- Contracts ---------- */

	/** Sends the customer the secure link to review and sign the contract. */
	public static function contract_sign_request( int $contract_id, bool $reminder = false ): bool {
		$contract = Contracts::find( $contract_id );

		if ( ! $contract ) {
			return false;
		}

		$language = \DriveBook\I18n::scope( $contract['booking_id'] ); // Customer's language until this function returns.
		$snapshot = $contract['snapshot'];
		$company  = (string) ( $snapshot['company']['name'] ?? get_bloginfo( 'name' ) );

		return Email::send(
			(string) ( $snapshot['customer']['email'] ?? '' ),
			$reminder
				/* translators: 1: contract number, 2: company name. */
				? sprintf( __( 'Reminder: your rental contract %1$s is waiting for your signature — %2$s', 'crisconnect-car-rental-booking' ), $contract['number'], $company )
				/* translators: 1: contract number, 2: company name. */
				: sprintf( __( 'Please sign your rental contract %1$s — %2$s', 'crisconnect-car-rental-booking' ), $contract['number'], $company ),
			sprintf(
				/* translators: 1: customer name, 2: vehicle, 3: pickup date, 4: signing link, 5: company name. */
				__( "Hi %1\$s,\n\nYour rental contract for %2\$s (pickup %3\$s) is ready.\n\nPlease review and sign it here:\n%4\$s\n\nThe link is personal; do not share it.\n\n%5\$s", 'crisconnect-car-rental-booking' ),
				(string) ( $snapshot['customer']['name'] ?? '' ),
				(string) ( $snapshot['vehicle']['name'] ?? '' ),
				self::datetime( (string) ( $snapshot['rental']['pickup'] ?? '' ) ),
				"\n\n[[button]]",
				$company
			),
			[
				'booking_id' => (int) $contract['booking_id'],
				'button' => [
					'label' => __( 'Review and sign the contract', 'crisconnect-car-rental-booking' ),
					'url'   => Contracts::sign_url( $contract ),
				],
			]
		);
	}

	/** Asks the customer to sign an extension (new return date / price) of their signed contract. */
	public static function extension_sign_request( int $contract_id, string $ext_id ): bool {
		$contract = Contracts::find( $contract_id );
		$ext      = $contract ? ( array_values( array_filter( $contract['extensions'], static fn( array $e ): bool => $e['id'] === $ext_id ) )[0] ?? null ) : null;

		if ( ! $ext || 'pending' !== $ext['status'] ) {
			return false;
		}

		$language = \DriveBook\I18n::scope( $contract['booking_id'] ); // Customer's language until this function returns.
		$snapshot = $contract['snapshot'];
		$company  = (string) ( $snapshot['company']['name'] ?? get_bloginfo( 'name' ) );
		$cur      = (string) ( $snapshot['pricing']['currency'] ?? '€' );

		return Email::send(
			(string) ( $snapshot['customer']['email'] ?? '' ),
			/* translators: 1: contract number, 2: company name. */
			sprintf( __( 'Please sign the extension of your rental contract %1$s — %2$s', 'crisconnect-car-rental-booking' ), $contract['number'], $company ),
			sprintf(
				/* translators: 1: customer name, 2: new return date, 3: new total, 4: signing link, 5: company name. */
				__( "Hi %1\$s,\n\nAs agreed, your rental is extended: return on %2\$s, new total %3\$s.\n\nPlease review and sign the extension here:\n%4\$s\n\nThe link is personal; do not share it.\n\n%5\$s", 'crisconnect-car-rental-booking' ),
				(string) ( $snapshot['customer']['name'] ?? '' ),
				self::datetime( (string) $ext['return_to'] ),
				number_format_i18n( (float) $ext['total_to'], 2 ) . ' ' . $cur,
				"\n\n[[button]]",
				$company
			),
			[
				'booking_id' => (int) $contract['booking_id'],
				'button'     => [
					'label' => __( 'Review and sign the extension', 'crisconnect-car-rental-booking' ),
					'url'   => Contracts::extension_sign_url( $ext ),
				],
			]
		);
	}

	/** Emails the contract PDF, now with the signed extension, to the customer (and a copy to the company). */
	public static function extension_signed( int $contract_id ): void {
		$contract = Contracts::find( $contract_id );

		if ( ! $contract || ! is_email( $contract['snapshot']['customer']['email'] ?? '' ) ) {
			return;
		}

		$language = \DriveBook\I18n::scope( $contract['booking_id'] ); // Customer's language until this function returns.
		$file     = trailingslashit( get_temp_dir() ) . sanitize_file_name( $contract['number'] ) . '.pdf';
		file_put_contents( $file, Contracts::pdf( $contract_id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$company = (string) ( $contract['snapshot']['company']['name'] ?? get_bloginfo( 'name' ) );

		Email::send(
			(string) $contract['snapshot']['customer']['email'],
			/* translators: 1: contract number, 2: company name. */
			sprintf( __( 'Extension signed — rental contract %1$s — %2$s', 'crisconnect-car-rental-booking' ), $contract['number'], $company ),
			sprintf(
				/* translators: 1: customer name, 2: company name. */
				__( "Hi %1\$s,\n\nThank you. Your rental contract with the signed extension is attached to this email.\n\n%2\$s", 'crisconnect-car-rental-booking' ),
				(string) ( $contract['snapshot']['customer']['name'] ?? '' ),
				$company
			),
			[
				'booking_id'  => (int) $contract['booking_id'],
				'headers'     => [ 'Bcc: ' . Settings::notify_email() ],
				'attachments' => [ $file ],
			]
		);

		wp_delete_file( $file );
	}

	/** Emails the signed PDF to the customer (and a copy to the company). */
	public static function contract_signed( int $contract_id ): void {
		$contract = Contracts::find( $contract_id );

		if ( ! $contract || ! is_email( $contract['snapshot']['customer']['email'] ?? '' ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$language = \DriveBook\I18n::scope( $contract['booking_id'] ); // Customer's language until this function returns.
		$file = trailingslashit( get_temp_dir() ) . sanitize_file_name( $contract['number'] ) . '.pdf';
		file_put_contents( $file, Contracts::pdf( $contract_id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$company = (string) ( $contract['snapshot']['company']['name'] ?? get_bloginfo( 'name' ) );

		Email::send(
			(string) $contract['snapshot']['customer']['email'],
			/* translators: 1: contract number, 2: company name. */
			sprintf( __( 'Your signed rental contract %1$s — %2$s', 'crisconnect-car-rental-booking' ), $contract['number'], $company ),
			sprintf(
				/* translators: 1: customer name, 2: company name. */
				__( "Hi %1\$s,\n\nThank you. Your signed rental contract is attached to this email.\n\n%2\$s", 'crisconnect-car-rental-booking' ),
				(string) ( $contract['snapshot']['customer']['name'] ?? '' ),
				$company
			),
			[
				'booking_id' => (int) $contract['booking_id'],
				'headers'     => [ 'Bcc: ' . Settings::notify_email() ],
				'attachments' => [ $file ],
			]
		);

		wp_delete_file( $file );
	}

	/* ---------- Invoices ---------- */

	/** Sends an issued invoice PDF to the customer (copy to the notification address). */
	public static function invoice( array $invoice, string $pdf_path, string $filename ): bool {
		$language = \DriveBook\I18n::scope( (int) ( $invoice['booking_id'] ?? 0 ) ); // Customer's language until this function returns.
		$to      = (string) ( $invoice['data']['customer']['email'] ?? '' );
		$company = Settings::company()['name'];
		$title   = Invoicing::title( $invoice );
		$copy    = trailingslashit( get_temp_dir() ) . $filename;

		if ( ! is_email( $to ) || ! copy( $pdf_path, $copy ) ) {
			return false;
		}

		$sent = Email::send(
			$to,
			/* translators: 1: document type and number, 2: company name. */
			sprintf( __( '%1$s — %2$s', 'crisconnect-car-rental-booking' ), $title, $company ),
			sprintf(
				/* translators: 1: customer name, 2: document type and number, 3: company name. */
				__( "Hi %1\$s,\n\nPlease find attached your %2\$s.\n\nThank you for choosing us.\n%3\$s", 'crisconnect-car-rental-booking' ),
				(string) ( $invoice['data']['customer']['name'] ?? '' ),
				$title,
				$company
			),
			[
				'booking_id' => (int) ( $invoice['booking_id'] ?? 0 ),
				'headers'     => [ 'Bcc: ' . Settings::notify_email() ],
				'attachments' => [ $copy ],
			]
		);

		wp_delete_file( $copy );

		return $sent;
	}

	/* ---------- Payments ---------- */

	/** Receipt for an online payment. */
	public static function payment_received( int $booking_id, float $amount ): bool {
		$language = \DriveBook\I18n::scope( $booking_id ); // Customer's language until this function returns.
		$company = Settings::company()['name'];
		$balance = Payments::balance( $booking_id );

		return Email::send(
			(string) get_post_meta( $booking_id, Booking::META_CUSTOMER_EMAIL, true ),
			/* translators: 1: booking ID, 2: company name. */
			sprintf( __( 'Payment received for booking #%1$d — %2$s', 'crisconnect-car-rental-booking' ), $booking_id, $company ),
			sprintf(
				/* translators: 1: customer name, 2: company name. */
				__( "Hi %1\$s,\n\nWe received your payment. Thank you!\n\n[[details]]\n\n%2\$s", 'crisconnect-car-rental-booking' ),
				(string) get_post_meta( $booking_id, Booking::META_CUSTOMER_NAME, true ),
				$company
			),
			[
				'booking_id' => $booking_id,
				'rows'    => [
					__( 'Booking', 'crisconnect-car-rental-booking' )        => '#' . $booking_id,
					__( 'Amount paid', 'crisconnect-car-rental-booking' )    => self::money( $amount ),
					__( 'Still to pay', 'crisconnect-car-rental-booking' )   => $balance > 0 ? self::money( $balance ) : '',
				],
				'headers' => [ 'Bcc: ' . Settings::notify_email() ],
			]
		);
	}

	/** Sends the customer a link to pay online. */
	public static function payment_link( int $booking_id, string $url, float $amount ): bool {
		$language = \DriveBook\I18n::scope( $booking_id ); // Customer's language until this function returns.
		$company = Settings::company()['name'];

		return Email::send(
			(string) get_post_meta( $booking_id, Booking::META_CUSTOMER_EMAIL, true ),
			/* translators: 1: booking ID, 2: company name. */
			sprintf( __( 'Payment link for booking #%1$d — %2$s', 'crisconnect-car-rental-booking' ), $booking_id, $company ),
			sprintf(
				/* translators: 1: customer name, 2: amount, 3: company name. */
				__( "Hi %1\$s,\n\nYou can pay %2\$s for your booking securely online:\n\n[[button]]\n\n[[details]]\n\n%3\$s", 'crisconnect-car-rental-booking' ),
				(string) get_post_meta( $booking_id, Booking::META_CUSTOMER_NAME, true ),
				self::money( $amount ),
				$company
			),
			[
				'booking_id' => $booking_id,
				'rows'   => self::booking_rows( $booking_id ),
				'button' => [
					/* translators: %s: amount. */
					'label' => sprintf( __( 'Pay %s', 'crisconnect-car-rental-booking' ), self::money( $amount ) ),
					'url'   => $url,
				],
			]
		);
	}

	/** Sample message for the "send test email" button in the settings. */
	public static function test( string $to ): bool {
		$company = Settings::company()['name'];

		return Email::send(
			$to,
			/* translators: %s: company name. */
			sprintf( __( 'Test email — %s', 'crisconnect-car-rental-booking' ), $company ),
			/* translators: %s: company name. */
			sprintf( __( "Hi,\n\nThis is how your customers will see the emails sent by CrisConnect Car Rental.\n\n[[details]]\n\n[[button]]\n\n%s", 'crisconnect-car-rental-booking' ), $company ),
			[
				'rows'   => [
					__( 'Vehicle', 'crisconnect-car-rental-booking' ) => 'Renault Clio · AA-00-AA',
					__( 'Pickup', 'crisconnect-car-rental-booking' )  => self::datetime( current_time( 'mysql' ) ),
					__( 'Total', 'crisconnect-car-rental-booking' )   => self::money( 152.5 ),
				],
				'button' => [
					'label' => __( 'Example button', 'crisconnect-car-rental-booking' ),
					'url'   => home_url( '/' ),
				],
			]
		);
	}

	/* ---------- Helpers ---------- */

	/**
	 * Booking details as label → value rows.
	 *
	 * @return array<string, string>
	 */
	public static function booking_rows( int $booking_id ): array {
		$meta       = static fn( string $key ) => get_post_meta( $booking_id, $key, true );
		$vehicle_id = (int) $meta( Booking::META_VEHICLE );
		$plate      = $vehicle_id ? (string) get_post_meta( $vehicle_id, '_drivebook_plate', true ) : '';
		$pickup_loc = Locations::find( (int) $meta( Booking::META_PICKUP_LOCATION ) );
		$return_loc = Locations::find( (int) $meta( Booking::META_RETURN_LOCATION ) );
		$extras     = $meta( Booking::META_EXTRAS );
		$fare       = $meta( Booking::META_PRICE_TYPE );
		$tax        = $meta( Booking::META_TAX );
		$deposit    = (float) $meta( Booking::META_DEPOSIT );
		$quote      = $meta( Booking::META_QUOTE );
		$total      = self::money( (float) $meta( Booking::META_TOTAL ) );

		if ( is_array( $tax ) && ! empty( $tax['rate'] ) ) {
			$rate = rtrim( rtrim( number_format( (float) $tax['rate'], 2, '.', '' ), '0' ), '.' );
			// A tax named "IVA 22%" would otherwise read "IVA 22% 22%".
			/* translators: 1: tax name, 2: tax rate. */
			$total .= ' (' . sprintf( __( 'includes %1$s %2$s%%', 'crisconnect-car-rental-booking' ), trim( str_replace( $rate . '%', '', (string) $tax['name'] ) ), $rate ) . ')';
		}

		return array_filter(
			[
				__( 'Booking', 'crisconnect-car-rental-booking' )         => '#' . $booking_id,
				__( 'Vehicle', 'crisconnect-car-rental-booking' )         => trim( \DriveBook\Services\Fleet::title( $vehicle_id ) . ( $plate ? ' · ' . $plate : '' ) ),
				__( 'Pickup', 'crisconnect-car-rental-booking' )          => self::datetime( (string) $meta( Booking::META_PICKUP ) ) . ( $pickup_loc ? "\n" . $pickup_loc['name'] : '' ),
				__( 'Arrival flight', 'crisconnect-car-rental-booking' )  => (string) $meta( Booking::META_FLIGHT ),
				__( 'Return', 'crisconnect-car-rental-booking' )          => self::datetime( (string) $meta( Booking::META_RETURN ) ) . ( $return_loc ? "\n" . $return_loc['name'] : '' ),
				__( 'Fare', 'crisconnect-car-rental-booking' )            => is_array( $fare ) ? (string) ( $fare['name'] ?? '' ) : '',
				__( 'Extras', 'crisconnect-car-rental-booking' )          => is_array( $extras ) ? implode( ', ', wp_list_pluck( $extras, 'name' ) ) : '',
				__( 'Coupon', 'crisconnect-car-rental-booking' )          => is_array( $quote ) && ! empty( $quote['coupon'] ) ? $quote['coupon']['code'] . ' (- ' . self::money( (float) $quote['coupon']['amount'] ) . ')' : '',
				__( 'Total', 'crisconnect-car-rental-booking' )           => $total,
				__( 'Deposit', 'crisconnect-car-rental-booking' )         => $deposit > 0 ? self::money( $deposit ) : '',
			]
		);
	}

	private static function money( float $amount ): string {
		return number_format_i18n( $amount, 2 ) . ' ' . Settings::currency_symbol();
	}

	private static function datetime( string $mysql ): string {
		return '' !== $mysql ? mysql2date( 'd/m/Y H:i', $mysql ) : '';
	}
}
