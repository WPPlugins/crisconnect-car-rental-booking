<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin deactivation. Data is intentionally preserved;
 * removal happens in uninstall.php.
 */
final class Deactivator {

	public static function deactivate(): void {
		flush_rewrite_rules();
		wp_clear_scheduled_hook( 'drivebook_invoicing_keepalive' );
		wp_unschedule_hook( 'drivebook_auto_invoice' );
		wp_clear_scheduled_hook( Services\Mailer::CRON );
	}
}
