<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * REST endpoints for the Settings view. Admin-only.
 */
final class SettingsController {

	public static function register(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'get' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, 'save' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings/booking-form',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'save_booking_form' ],
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);

		// A booking website outside WordPress sends this key with its requests: they are not
		// held to the per-IP limit (every booking comes from that site's server). Shown once.
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings/site-key',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static fn() => rest_ensure_response( [ 'key' => \DriveBook\Api\PublicController::new_site_key() ] ),
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings/company',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'save_company' ],
				'permission_callback' => [ self::class, 'can_manage' ],
			]
		);
	}

	public static function can_manage(): bool {
		return current_user_can( \DriveBook\Capabilities::SETTINGS );
	}

	public static function get(): \WP_REST_Response {
		return rest_ensure_response(
			[
				'currency'           => Settings::currency(),
				'currencies'         => Settings::CURRENCIES,
				'notify_email'       => (string) get_option( 'drivebook_notify_email', '' ),
				'admin_email'        => (string) get_option( 'admin_email' ),
				'remove_data'        => Settings::remove_data_on_uninstall(),
				'prices_include_tax' => Settings::prices_include_tax(),
				'wash_after_return'  => Settings::wash_after_return(),
				'fuel_eighth_price'  => Settings::fuel_eighth_price(),
				'fuel_flat_fee'      => Settings::fuel_flat_fee(),
				'company'            => Settings::company(),
				'contract_prefix'    => Settings::contract_prefix(),
				// The main text, in the site language whatever the admin user's language.
				'contract_terms'     => \DriveBook\I18n::in( get_locale(), [ Settings::class, 'contract_terms' ] ),
				'contract_terms_en'  => (string) get_option( 'drivebook_contract_terms_en', '' ),
				'contract_terms_fr'  => (string) get_option( 'drivebook_contract_terms_fr', '' ),
				'default_terms'      => Settings::default_terms(),
				'extension_signature' => '0' !== get_option( 'drivebook_extension_signature', '1' ),
				'extension_note'     => (string) get_option( 'drivebook_extension_note', '' ),
				'booking_form'       => Settings::booking_form(),
				'site_key_set'       => '' !== (string) get_option( \DriveBook\Api\PublicController::SITE_KEY_OPTION, '' ),
				'booking_form_fields' => array_map( static fn( array $d ): string => $d['label'], Settings::booking_form_fields() ),
			]
		);
	}

	/** Company details and contract wording (separate form in the Settings view). */
	public static function save_company( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$company = (array) $request->get_param( 'company' );
		$email   = (string) ( $company['email'] ?? '' );

		if ( '' !== $email && ! is_email( $email ) ) {
			return new \WP_Error( 'drivebook_invalid_email', __( 'Invalid email address.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		update_option(
			'drivebook_company',
			[
				'name'    => sanitize_text_field( (string) ( $company['name'] ?? '' ) ),
				'nif'     => sanitize_text_field( (string) ( $company['nif'] ?? '' ) ),
				'address' => sanitize_text_field( (string) ( $company['address'] ?? '' ) ),
				'phone'   => sanitize_text_field( (string) ( $company['phone'] ?? '' ) ),
				'email'   => sanitize_email( $email ),
				'logo_id' => wp_attachment_is_image( absint( (string) ( $company['logo_id'] ?? 0 ) ) ) ? absint( (string) $company['logo_id'] ) : 0,
				// The setup assistant does not send the stamp: keep the saved one.
				'stamp_id' => array_key_exists( 'stamp_id', $company )
					? ( wp_attachment_is_image( absint( (string) $company['stamp_id'] ) ) ? absint( (string) $company['stamp_id'] ) : 0 )
					: Settings::company()['stamp_id'],
			]
		);
		update_option( 'drivebook_contract_prefix', sanitize_text_field( (string) $request->get_param( 'contract_prefix' ) ) );

		$terms = sanitize_textarea_field( (string) $request->get_param( 'contract_terms' ) );
		// Saving the untouched default keeps following future default updates/translations.
		update_option( 'drivebook_contract_terms', trim( $terms ) === trim( Settings::default_terms() ) ? '' : $terms );

		// Contract extensions: whether the customer signs by default, and the note pre-filled on each one.
		if ( null !== $request->get_param( 'extension_signature' ) ) {
			update_option( 'drivebook_extension_signature', rest_sanitize_boolean( $request->get_param( 'extension_signature' ) ) ? '1' : '0' );
			update_option( 'drivebook_extension_note', sanitize_text_field( (string) $request->get_param( 'extension_note' ) ) );
		}

		// English version for English-speaking customers; empty = they get the main text.
		foreach ( [ 'en', 'fr' ] as $language ) {
			if ( null !== $request->get_param( 'contract_terms_' . $language ) ) {
				update_option( 'drivebook_contract_terms_' . $language, trim( sanitize_textarea_field( (string) $request->get_param( 'contract_terms_' . $language ) ) ) );
			}
		}

		return self::get();
	}

	/** Which customer fields the public booking form asks for, and the terms checkbox. */
	public static function save_booking_form( \WP_REST_Request $request ): \WP_REST_Response {
		$fields = [];

		foreach ( array_keys( Settings::booking_form_fields() ) as $key ) {
			$mode           = (string) ( ( (array) $request->get_param( 'fields' ) )[ $key ] ?? '' );
			$fields[ $key ] = in_array( $mode, [ 'off', 'optional', 'required' ], true ) ? $mode : 'off';
		}

		update_option(
			'drivebook_booking_form',
			[
				'fields'     => $fields,
				'terms'      => rest_sanitize_boolean( $request->get_param( 'terms' ) ),
				'terms_page' => absint( (string) $request->get_param( 'terms_page' ) ),
				'accent'     => (string) sanitize_hex_color( strtolower( trim( (string) $request->get_param( 'accent' ) ) ) ),
			]
		);

		return self::get();
	}

	public static function save( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$currency = strtoupper( sanitize_text_field( (string) $request->get_param( 'currency' ) ) );

		if ( ! isset( Settings::CURRENCIES[ $currency ] ) ) {
			return new \WP_Error( 'drivebook_invalid_currency', __( 'Invalid currency.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		$email = (string) $request->get_param( 'notify_email' );

		if ( '' !== $email && ! is_email( $email ) ) {
			return new \WP_Error( 'drivebook_invalid_email', __( 'Invalid notification email.', 'crisconnect-car-rental-booking' ), [ 'status' => 400 ] );
		}

		update_option( 'drivebook_currency', $currency );
		update_option( 'drivebook_notify_email', sanitize_email( $email ) );
		update_option( 'drivebook_remove_data_on_uninstall', rest_sanitize_boolean( $request->get_param( 'remove_data' ) ) ? '1' : '' );
		update_option( 'drivebook_prices_include_tax', rest_sanitize_boolean( $request->get_param( 'prices_include_tax' ) ) ? '1' : '' );

		if ( null !== $request->get_param( 'fuel_eighth_price' ) ) {
			update_option( 'drivebook_fuel_eighth_price', (string) round( max( 0, (float) $request->get_param( 'fuel_eighth_price' ) ), 2 ) );
		}

		if ( null !== $request->get_param( 'fuel_flat_fee' ) ) {
			update_option( 'drivebook_fuel_flat_fee', (string) round( max( 0, (float) $request->get_param( 'fuel_flat_fee' ) ), 2 ) );
		}

		if ( null !== $request->get_param( 'wash_after_return' ) ) {
			update_option( 'drivebook_wash_after_return', rest_sanitize_boolean( $request->get_param( 'wash_after_return' ) ) ? '1' : '0' );
		}

		return self::get();
	}
}
