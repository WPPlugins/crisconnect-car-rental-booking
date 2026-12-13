<?php
/**
 * [crisconnect_car_rental] template. Override: {theme}/drivebook/search.php
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="dbk-search" id="dbk-search">
	<form class="dbk-search-form" id="dbk-search-form">
		<div class="dbk-field dbk-field--loc" hidden>
			<label for="dbk-pickup-location"><?php esc_html_e( 'Pickup location', 'crisconnect-car-rental-booking' ); ?></label>
			<select id="dbk-pickup-location" name="pickup_location"></select>
		</div>
		<div class="dbk-field dbk-field--loc" hidden>
			<label for="dbk-return-location"><?php esc_html_e( 'Return location', 'crisconnect-car-rental-booking' ); ?></label>
			<select id="dbk-return-location" name="return_location"></select>
		</div>
		<div class="dbk-field">
			<label for="dbk-pickup"><?php esc_html_e( 'Pickup', 'crisconnect-car-rental-booking' ); ?></label>
			<input type="datetime-local" id="dbk-pickup" name="pickup" required>
		</div>
		<div class="dbk-field">
			<label for="dbk-return"><?php esc_html_e( 'Return', 'crisconnect-car-rental-booking' ); ?></label>
			<input type="datetime-local" id="dbk-return" name="return" required>
		</div>
		<button type="submit" class="dbk-btn dbk-btn--search"><?php esc_html_e( 'Search', 'crisconnect-car-rental-booking' ); ?></button>
	</form>
	<div class="dbk-results" id="dbk-results"></div>
</div>
