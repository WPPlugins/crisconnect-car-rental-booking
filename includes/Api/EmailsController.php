<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Capabilities;
use DriveBook\Services\Email;
use DriveBook\Services\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * Email settings: which automatic emails go out, their look, and a test send.
 */
final class EmailsController {

	public static function register(): void {
		$routes = [
			[ 'GET', '/settings/emails', 'get' ],
			[ 'PUT', '/settings/emails', 'save' ],
			[ 'POST', '/settings/emails/test', 'test' ],
		];

		// Calendar feed address: anyone working with bookings can subscribe; only settings can reset it.
		\DriveBook\Features::has( 'ical' ) && register_rest_route(
			Routes::REST_NAMESPACE,
			'/calendar-feed',
			[
				[ 'methods' => 'GET', 'callback' => [ self::class, 'feed' ], 'permission_callback' => static fn(): bool => current_user_can( Capabilities::BOOKINGS ) ],
				[ 'methods' => 'POST', 'callback' => [ self::class, 'reset_feed' ], 'permission_callback' => static fn(): bool => current_user_can( Capabilities::SETTINGS ) ],
			]
		);

		foreach ( $routes as [ $method, $route, $callback ] ) {
			register_rest_route(
				Routes::REST_NAMESPACE,
				$route,
				[
					'methods'             => $method,
					'callback'            => [ self::class, $callback ],
					'permission_callback' => static fn(): bool => current_user_can( Capabilities::SETTINGS ),
				]
			);
		}
	}

	public static function feed(): \WP_REST_Response {
		return rest_ensure_response(
			[
				'url'       => \DriveBook\Services\Ical::url(),
				'can_reset' => current_user_can( Capabilities::SETTINGS ),
			]
		);
	}

	public static function reset_feed(): \WP_REST_Response {
		\DriveBook\Services\Ical::regenerate();

		return self::feed();
	}

	public static function get(): \WP_REST_Response {
		return rest_ensure_response( Email::settings() + [ 'test_to' => wp_get_current_user()->user_email ] );
	}

	public static function save( \WP_REST_Request $request ): \WP_REST_Response {
		Email::save_settings( (array) $request->get_json_params() );

		return self::get();
	}

	public static function test( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$to = sanitize_email( (string) $request->get_param( 'to' ) ) ?: wp_get_current_user()->user_email;

		return Mailer::test( $to )
			? rest_ensure_response( [ 'sent' => $to ] )
			: new \WP_Error( 'drivebook_mail_failed', __( 'The email could not be sent.', 'crisconnect-car-rental-booking' ), [ 'status' => 500 ] );
	}
}
