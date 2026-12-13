<?php
declare( strict_types=1 );

namespace DriveBook\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * "Booking" custom post type — internal, never publicly queryable.
 */
final class Booking {

	public const POST_TYPE = 'drivebook_booking';

	public const STATUSES = [ 'pending', 'confirmed', 'active', 'completed', 'cancelled' ];

	/** Statuses that block the vehicle's calendar. */
	public const BLOCKING_STATUSES = [ 'pending', 'confirmed', 'active' ];

	public const META_VEHICLE = '_drivebook_vehicle_id';
	public const META_PICKUP  = '_drivebook_pickup';
	public const META_RETURN  = '_drivebook_return';
	public const META_STATUS  = '_drivebook_status';

	public const META_PICKUP_LOCATION = '_drivebook_pickup_location';
	public const META_RETURN_LOCATION = '_drivebook_return_location';

	public const META_CUSTOMER_ID    = '_drivebook_customer_id';
	public const META_CUSTOMER_NIF   = '_drivebook_customer_nif';
	public const META_CUSTOMER_NAME  = '_drivebook_customer_name';
	public const META_CUSTOMER_EMAIL = '_drivebook_customer_email';
	public const META_CUSTOMER_PHONE = '_drivebook_customer_phone';
	public const META_TOTAL          = '_drivebook_total';
	public const META_NOTES          = '_drivebook_notes';
	public const META_FLIGHT         = '_drivebook_flight';
	/** Exact place of delivery / collection when the location is only a town or area (hotel, street, door number). */
	public const META_PICKUP_ADDRESS = '_drivebook_pickup_address';
	public const META_RETURN_ADDRESS = '_drivebook_return_address';
	public const META_LANGUAGE       = '_drivebook_language'; // Customer language (I18n::LANGUAGES): emails, contract, signing page.
	public const META_TERMS_ACCEPTED = '_drivebook_terms_accepted'; // When the customer accepted the terms on the public form.
	public const META_EXTRAS         = '_drivebook_extras';
	public const META_TAX            = '_drivebook_tax';
	public const META_QUOTE          = '_drivebook_quote';
	public const META_SOURCE         = '_drivebook_source';

	/** Partner referral and the commission snapshot taken when the booking is saved. */
	public const META_PARTNER         = '_drivebook_partner_id';
	/** The partner's own booking number, sent through the partner API. */
	public const META_PARTNER_REFERENCE = '_drivebook_partner_reference';
	public const META_COMMISSION      = '_drivebook_commission';
	public const META_COMMISSION_PAID = '_drivebook_commission_paid';

	/** Delivery / collection records and task assignment. */
	public const META_CHECKOUT        = '_drivebook_checkout';
	public const META_CHECKIN         = '_drivebook_checkin';
	public const META_PICKUP_ASSIGNEE = '_drivebook_pickup_assignee';
	public const META_RETURN_ASSIGNEE = '_drivebook_return_assignee';
	public const META_PRICE_TYPE     = '_drivebook_price_type';
	public const META_DEPOSIT        = '_drivebook_booking_deposit';
	/** Vehicle swaps during the rental: list of [at, from, to]; META_VEHICLE is the car at the end. */
	public const META_SWAPS          = '_drivebook_vehicle_swaps';

	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'          => [
					'name'          => __( 'Bookings', 'crisconnect-car-rental-booking' ),
					'singular_name' => __( 'Booking', 'crisconnect-car-rental-booking' ),
					'add_new_item'  => __( 'Add New Booking', 'crisconnect-car-rental-booking' ),
					'edit_item'     => __( 'Edit Booking', 'crisconnect-car-rental-booking' ),
					'search_items'  => __( 'Search Bookings', 'crisconnect-car-rental-booking' ),
				],
				'public'          => false,
				'show_ui'         => false, // Managed entirely from the DriveBook admin app.
				'show_in_rest'    => false, // Exposed only via our own REST namespace.
				'supports'        => [ 'title' ],
				'capability_type' => 'post',
			]
		);
	}
}
