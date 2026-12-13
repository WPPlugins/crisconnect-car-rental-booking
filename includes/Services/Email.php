<?php
declare( strict_types=1 );

namespace DriveBook\Services;

use DriveBook\PostTypes\Booking;
use DriveBook\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * HTML email layout shared by every DriveBook message: company logo (or
 * name), text, an optional details table and button, and a footer with
 * the company contacts. A plain-text alternative is always attached.
 */
final class Email {

	public const OPTION = 'drivebook_emails';

	/** Booking meta: emails sent to the customer about it. */
	public const META_LOG = '_drivebook_email_log';

	/** Which automatic emails are sent, and when. */
	public static function settings(): array {
		$saved = (array) get_option( self::OPTION, [] );
		$bool  = static fn( string $key, bool $default = true ): bool => array_key_exists( $key, $saved ) ? (bool) $saved[ $key ] : $default;
		$hours = static fn( string $key ): int => max( 1, min( 168, (int) ( $saved[ $key ] ?? 24 ) ) );
		$color = (string) ( $saved['color'] ?? '' );

		return [
			'color'             => preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ? strtolower( $color ) : '#2456e6',
			'footer'            => (string) ( $saved['footer'] ?? '' ),
			'confirmed'         => $bool( 'confirmed' ),
			'cancelled'         => $bool( 'cancelled' ),
			'pickup_reminder'   => $bool( 'pickup_reminder' ),
			'pickup_hours'      => $hours( 'pickup_hours' ),
			'return_reminder'   => $bool( 'return_reminder' ),
			'return_hours'      => $hours( 'return_hours' ),
			'contract_reminder' => $bool( 'contract_reminder' ),
		];
	}

	public static function save_settings( array $input ): void {
		$next = self::settings();

		foreach ( [ 'confirmed', 'cancelled', 'pickup_reminder', 'return_reminder', 'contract_reminder' ] as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$next[ $key ] = rest_sanitize_boolean( $input[ $key ] );
			}
		}
		foreach ( [ 'pickup_hours', 'return_hours' ] as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$next[ $key ] = max( 1, min( 168, (int) $input[ $key ] ) );
			}
		}
		if ( array_key_exists( 'color', $input ) && preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $input['color'] ) ) {
			$next['color'] = strtolower( (string) $input['color'] );
		}
		if ( array_key_exists( 'footer', $input ) ) {
			$next['footer'] = sanitize_textarea_field( (string) $input['footer'] );
		}

		update_option( self::OPTION, $next, false );
	}

	/**
	 * Sends one email.
	 *
	 * @param string $text Plain text; blank lines separate paragraphs. The markers
	 *                     [[details]] and [[button]] place the table and the button
	 *                     (appended at the end when absent).
	 * @param array{rows?: array<string, string>, button?: array{label: string, url: string}, headers?: string[], attachments?: string[]} $options
	 */
	public static function send( string $to, string $subject, string $text, array $options = [] ): bool {
		if ( ! is_email( $to ) ) {
			return false;
		}

		$rows   = array_filter( (array) ( $options['rows'] ?? [] ), static fn( $v ): bool => '' !== trim( (string) $v ) );
		$button = $options['button'] ?? null;
		$plain  = self::plain( $text, $rows, $button );
		$html   = self::html( $subject, $text, $rows, $button );

		$alt = static function ( $phpmailer ) use ( $plain ): void {
			$phpmailer->AltBody = $plain;
		};
		add_action( 'phpmailer_init', $alt );

		// Customers see the company, not "WordPress", and their replies reach it. The From
		// address stays the site's own so SPF/DKIM keep passing; an SMTP plugin's name wins.
		$company   = \DriveBook\Settings::company();
		$from_name = static fn( string $name ): string => 'WordPress' === $name && '' !== trim( $company['name'] ) ? $company['name'] : $name;
		add_filter( 'wp_mail_from_name', $from_name );
		$headers = array_merge( [ 'Content-Type: text/html; charset=UTF-8' ], (array) ( $options['headers'] ?? [] ) );
		$has_reply = (bool) preg_grep( '/^reply-to:/i', $headers );
		if ( ! $has_reply && is_email( $company['email'] ) && strtolower( $company['email'] ) !== strtolower( $to ) ) {
			$headers[] = 'Reply-To: ' . $company['name'] . ' <' . $company['email'] . '>';
		}

		$sent = wp_mail( $to, $subject, $html, $headers, (array) ( $options['attachments'] ?? [] ) );

		remove_filter( 'wp_mail_from_name', $from_name );
		remove_action( 'phpmailer_init', $alt );

		// The Vik sync silences mail with this filter: nothing left the site, so nothing to record.
		if ( ! empty( $options['booking_id'] ) && ! has_filter( 'pre_wp_mail', '__return_true' ) ) {
			$log   = (array) get_post_meta( (int) $options['booking_id'], self::META_LOG, true );
			$log[] = [ 'at' => current_time( 'mysql' ), 'to' => $to, 'subject' => $subject, 'sent' => (bool) $sent ];
			update_post_meta( (int) $options['booking_id'], self::META_LOG, array_slice( $log, -50 ) );
		}

		return (bool) $sent;
	}

	/**
	 * Emails sent to the customer about a booking, newest first. Reminders sent before
	 * this list existed are shown from the time they were recorded.
	 *
	 * @return array<int, array{at: string, to: string, subject: string, sent: bool}>
	 */
	public static function log( int $booking_id ): array {
		$log = array_values( array_filter( (array) get_post_meta( $booking_id, self::META_LOG, true ), 'is_array' ) );

		if ( ! $log ) {
			$old = [
				'_drivebook_reminded_pickup' => __( 'Pickup reminder', 'crisconnect-car-rental-booking' ),
				'_drivebook_reminded_return' => __( 'Return reminder', 'crisconnect-car-rental-booking' ),
			];
			foreach ( $old as $key => $label ) {
				$at = (string) get_post_meta( $booking_id, $key, true );
				if ( '' !== $at ) {
					$log[] = [ 'at' => $at, 'to' => (string) get_post_meta( $booking_id, Booking::META_CUSTOMER_EMAIL, true ), 'subject' => $label, 'sent' => true ];
				}
			}
		}

		$log = array_reverse( $log ); // Same-second emails stay newest first: the sort below is stable.
		usort( $log, static fn( array $a, array $b ): int => strcmp( (string) $b['at'], (string) $a['at'] ) );

		return $log;
	}

	/** Plain-text version: same content, table as "Label: value" lines. */
	public static function plain( string $text, array $rows, ?array $button ): string {
		$table = implode( "\n", array_map( static fn( $k, $v ): string => $k . ': ' . $v, array_keys( $rows ), $rows ) );
		$link  = $button ? $button['label'] . ': ' . $button['url'] : '';

		$out = str_contains( $text, '[[details]]' ) ? str_replace( '[[details]]', $table, $text ) : trim( $text . ( $table ? "\n\n" . $table : '' ) );
		$out = str_contains( $out, '[[button]]' ) ? str_replace( '[[button]]', $link, $out ) : trim( $out . ( $link ? "\n\n" . $link : '' ) );

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $out ) );
	}

	public static function html( string $subject, string $text, array $rows, ?array $button ): string {
		$settings = self::settings();
		$company  = Settings::company();
		$color    = $settings['color'];
		$font     = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";

		$table = '';
		if ( $rows ) {
			$cells = '';
			foreach ( $rows as $label => $value ) {
				$cells .= '<tr>'
					. '<td style="padding:9px 12px;border-bottom:1px solid #e5e9f2;color:#64748b;font-size:13px;white-space:nowrap;vertical-align:top;">' . esc_html( (string) $label ) . '</td>'
					. '<td style="padding:9px 12px;border-bottom:1px solid #e5e9f2;color:#1e293b;font-size:14px;font-weight:600;">' . nl2br( esc_html( (string) $value ) ) . '</td>'
					. '</tr>';
			}
			$table = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0;border:1px solid #e5e9f2;border-radius:10px;border-collapse:separate;overflow:hidden;">' . $cells . '</table>';
		}

		$cta = '';
		if ( $button ) {
			$cta = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px 0;"><tr><td style="border-radius:8px;background:' . esc_attr( $color ) . ';">'
				. '<a href="' . esc_url( $button['url'] ) . '" style="display:inline-block;padding:13px 26px;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;' . $font . '">' . esc_html( $button['label'] ) . '</a>'
				. '</td></tr></table>';
		}

		$body = '';
		$has  = [ 'details' => false, 'button' => false ];

		foreach ( preg_split( "/\n{2,}/", trim( $text ) ) ?: [] as $block ) {
			$block = trim( $block );

			if ( '[[details]]' === $block ) {
				$body          .= $table;
				$has['details'] = true;
			} elseif ( '[[button]]' === $block ) {
				$body         .= $cta;
				$has['button'] = true;
			} elseif ( '' !== $block ) {
				$body .= '<p style="margin:0 0 14px;color:#1e293b;font-size:15px;line-height:1.55;">' . nl2br( esc_html( $block ) ) . '</p>';
			}
		}

		$body .= ( $has['details'] ? '' : $table ) . ( $has['button'] ? '' : $cta );

		$brand = $company['logo_url']
			? '<img src="' . esc_url( $company['logo_url'] ) . '" alt="' . esc_attr( $company['name'] ) . '" style="max-height:56px;max-width:220px;border:0;display:block;">'
			: '<span style="font-size:20px;font-weight:700;color:' . esc_attr( $color ) . ';">' . esc_html( $company['name'] ) . '</span>';

		$contacts = implode( ' · ', array_filter( [ $company['name'], $company['address'], $company['phone'], $company['email'] ] ) );
		$footer   = '' !== trim( $settings['footer'] ) ? '<p style="margin:0 0 6px;">' . nl2br( esc_html( $settings['footer'] ) ) . '</p>' : '';

		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f6fa;' . $font . '">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fa;padding:24px 12px;"><tr><td align="center">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">'
			. '<tr><td style="padding:8px 4px 18px;">' . $brand . '</td></tr>'
			. '<tr><td style="background:#ffffff;border-radius:14px;border-top:4px solid ' . esc_attr( $color ) . ';padding:28px 28px 16px;">' . $body . '</td></tr>'
			. '<tr><td style="padding:16px 8px;color:#94a3b8;font-size:12px;line-height:1.5;text-align:center;">' . $footer . esc_html( $contacts ) . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}
}
