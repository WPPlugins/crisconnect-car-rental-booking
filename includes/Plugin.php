<?php
declare( strict_types=1 );

namespace DriveBook;

defined( 'ABSPATH' ) || exit;

/**
 * Core plugin bootstrap. Wires every module into WordPress hooks.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	private bool $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'init', [ $this, 'init' ] );
		add_action( 'rest_api_init', [ Api\Routes::class, 'register' ] );

		( new Frontend\Shortcodes() )->register_hooks();
		Services\Mailer::register_hooks();

		// Modules that only exist with the DriveBook Pro add-on.
		if ( Features::has( 'contracts' ) ) {
			( new Frontend\ContractSignPage() )->register_hooks();
		}
		if ( Features::has( 'partners' ) ) {
			( new Frontend\Referral() )->register_hooks();
		}
		if ( Features::has( 'ical' ) ) {
			add_action( 'template_redirect', [ Services\Ical::class, 'maybe_serve' ], 0 );
		}
		if ( Features::has( 'invoicing' ) ) {
			Services\Invoicing::register_hooks();
		}

		if ( is_admin() ) {
			( new Admin\Menu() )->register_hooks();
		}
		// Plugins list: "Pro version" link next to Deactivate when the Pro add-on isn't installed.
		add_filter( 'plugin_action_links_' . plugin_basename( DRIVEBOOK_FILE ), [ Admin\Menu::class, 'action_links' ] );

		/**
		 * Fires after DriveBook core is bootstrapped.
		 *
		 * Pro and third-party add-ons hook here.
		 *
		 * @param Plugin $plugin Main plugin instance.
		 */
		do_action( 'drivebook_loaded', $this );
	}

	public function init(): void {
		I18n::load();
		PostTypes\Vehicle::register();
		PostTypes\Booking::register();
		Taxonomies::register();
		Database\Schema::maybe_upgrade();
		Capabilities::maybe_install();
	}
}
