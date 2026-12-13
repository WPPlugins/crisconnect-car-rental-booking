<?php
/**
 * DriveBook admin app shell. Views are rendered client-side into #db-view.
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="drivebook-app" class="db-app">
	<aside class="db-sidebar">
		<div class="db-logo">
			<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/><path d="M12 3v6M5.5 17.5l4-3.5M18.5 17.5l-4-3.5"/></svg>
			<span><?php echo esc_html( \DriveBook\Admin\Menu::product_name() ); ?></span>
		</div>
		<nav class="db-nav">
			<a href="#/dashboard" data-route="dashboard">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
				<span><?php esc_html_e( 'Dashboard', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php if ( \DriveBook\Features::has( 'operations' ) ) : ?>
			<a href="#/operations" data-route="operations">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7z"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17" cy="17.5" r="1.8"/></svg>
				<span><?php esc_html_e( 'Operations', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
			<a href="#/fleet" data-route="fleet">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l1.7-4.6A2 2 0 0 1 8.6 6h6.8a2 2 0 0 1 1.9 1.4L19 12"/><rect x="3" y="12" width="18" height="5" rx="1.5"/><circle cx="7.5" cy="17.5" r="1.6"/><circle cx="16.5" cy="17.5" r="1.6"/></svg>
				<span><?php esc_html_e( 'Fleet', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<a href="#/bookings" data-route="bookings">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4a3 3 0 0 1 6 0"/><path d="M9 11h6M9 15h6M9 18h3"/></svg>
				<span><?php esc_html_e( 'Bookings', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php if ( current_user_can( \DriveBook\Capabilities::BOOKINGS ) ) : ?>
			<?php if ( \DriveBook\Features::has( 'contracts' ) ) : ?>
			<a href="#/contracts" data-route="contracts">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/><path d="M8 17c1.5-2 2.5-2 3.5 0s2 2 4.5-1"/></svg>
				<span><?php esc_html_e( 'Contracts', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
			<a href="#/customers" data-route="customers">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M21.5 20a6.5 6.5 0 0 0-4-6"/></svg>
				<span><?php esc_html_e( 'Customers', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
			<a href="#/calendar" data-route="calendar">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>
				<span><?php esc_html_e( 'Calendar', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php if ( current_user_can( \DriveBook\Capabilities::FINANCE ) ) : ?>
			<?php if ( \DriveBook\Features::has( 'reports' ) ) : ?>
			<a href="#/reports" data-route="reports">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg>
				<span><?php esc_html_e( 'Reports', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
			<?php if ( \DriveBook\Features::has( 'partners' ) ) : ?>
			<a href="#/partners" data-route="partners">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 11l4-4 4 2 3-2 4 1 5 3"/><path d="M6 7v6l5 5a1.5 1.5 0 0 0 2-2l-1-1m0 0 2 2a1.5 1.5 0 0 0 2-2l-2-2m0 0 1.5 1.5a1.5 1.5 0 0 0 2-2L18 11"/></svg>
				<span><?php esc_html_e( 'Partners', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
			<?php endif; ?>
			<?php if ( current_user_can( \DriveBook\Capabilities::TEAM ) ) : ?>
			<?php if ( \DriveBook\Features::has( 'team' ) ) : ?>
			<a href="#/team" data-route="team">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6z"/><path d="M9 12l2 2 4-4"/></svg>
				<span><?php esc_html_e( 'Team', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
			<?php endif; ?>
			<?php if ( current_user_can( \DriveBook\Capabilities::SETTINGS ) ) : ?>
			<a href="#/settings" data-route="settings">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3"/><path d="M1 14h6M9 8h6M17 16h6"/></svg>
				<span><?php esc_html_e( 'Settings', 'crisconnect-car-rental-booking' ); ?></span>
			</a>
			<?php endif; ?>
		</nav>
		<div class="db-sidebar-footer">CrisConnect Car Rental <?php echo esc_html( DRIVEBOOK_VERSION ); ?></div>
	</aside>
	<div class="db-main">
		<header class="db-topbar">
			<h1 id="db-page-title"></h1>
			<div id="db-topbar-actions"></div>
		</header>
		<main id="db-view"></main>
	</div>
</div>
