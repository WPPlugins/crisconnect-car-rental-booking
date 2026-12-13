<?php
declare( strict_types=1 );

namespace DriveBook\Api;

use DriveBook\Capabilities;
use DriveBook\Services\Setup;

defined( 'ABSPATH' ) || exit;

/**
 * First-run setup: status, booking page and demo data.
 */
final class SetupController {

	public static function register(): void {
		$routes = [
			[ '/setup', 'GET', 'status' ],
			[ '/setup/booking-page', 'POST', 'booking_page' ],
			[ '/setup/demo', 'POST', 'install_demo' ],
			[ '/setup/demo', 'DELETE', 'remove_demo' ],
			[ '/setup/demo/refresh', 'POST', 'refresh_demo' ],
			[ '/setup/done', 'POST', 'done' ],
		];

		foreach ( $routes as [ $route, $method, $callback ] ) {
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

	public static function status(): \WP_REST_Response {
		return rest_ensure_response( Setup::status() );
	}

	public static function booking_page( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = Setup::set_booking_page( absint( (string) $request->get_param( 'page_id' ) ) );

		return is_wp_error( $result ) ? $result : self::status();
	}

	public static function install_demo(): \WP_REST_Response|\WP_Error {
		$result = Setup::install_demo();

		return is_wp_error( $result ) ? $result : rest_ensure_response( [ 'created' => $result ] + Setup::status() );
	}

	public static function refresh_demo(): \WP_REST_Response|\WP_Error {
		$result = Setup::refresh_demo();

		return is_wp_error( $result ) ? $result : rest_ensure_response( [ 'created' => $result ] + Setup::status() );
	}

	public static function remove_demo(): \WP_REST_Response|\WP_Error {
		$result = Setup::remove_demo();

		return is_wp_error( $result ) ? $result : self::status();
	}

	public static function done( \WP_REST_Request $request ): \WP_REST_Response {
		if ( false === $request->get_param( 'done' ) ) {
			delete_option( Setup::DONE_OPTION );
		} else {
			update_option( Setup::DONE_OPTION, 1 );
		}

		return self::status();
	}
}
