<?php
declare( strict_types=1 );

namespace DriveBook\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the custom table definitions and versioned upgrades.
 *
 * Vehicles and bookings live as Custom Post Types; contracts, drivers
 * and per-vehicle costs are relational data and live in custom tables.
 */
final class Schema {

	private const DB_VERSION        = '25';
	private const DB_VERSION_OPTION = 'drivebook_db_version';

	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_tables();
		}
	}

	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$prefix          = $wpdb->prefix . 'drivebook_';

		dbDelta(
			"CREATE TABLE {$prefix}contracts (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				booking_id BIGINT(20) UNSIGNED NOT NULL,
				customer_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				vehicle_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				contract_number VARCHAR(50) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'draft',
				snapshot LONGTEXT NULL,
				terms LONGTEXT NULL,
				content_hash CHAR(64) NULL,
				token CHAR(32) NULL,
				mileage_out INT UNSIGNED NULL,
				fuel_out TINYINT UNSIGNED NULL,
				mileage_in INT UNSIGNED NULL,
				fuel_in TINYINT UNSIGNED NULL,
				notes TEXT NULL,
				return_notes TEXT NULL,
				swaps LONGTEXT NULL,
				extensions LONGTEXT NULL,
				signature_file VARCHAR(255) NULL,
				signed_name VARCHAR(190) NULL,
				signed_ip VARCHAR(45) NULL,
				signed_ua VARCHAR(255) NULL,
				sign_method VARCHAR(20) NULL,
				pdf_document_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				pdf_path VARCHAR(255) NULL,
				signed_at DATETIME NULL,
				issued_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				issued_at DATETIME NULL,
				returned_at DATETIME NULL,
				link_sent_at DATETIME NULL,
				reminded_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY booking_id (booking_id),
				KEY token (token),
				UNIQUE KEY contract_number (contract_number)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}drivers (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				booking_id BIGINT(20) UNSIGNED NOT NULL,
				full_name VARCHAR(190) NOT NULL,
				birth_date DATE NULL,
				license_number VARCHAR(60) NOT NULL,
				license_issue_date DATE NULL,
				license_expiry DATE NULL,
				email VARCHAR(190) NULL,
				phone VARCHAR(40) NULL,
				is_primary TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY booking_id (booking_id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}vehicle_costs (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				vehicle_id BIGINT(20) UNSIGNED NOT NULL,
				cost_type VARCHAR(50) NOT NULL,
				amount DECIMAL(10,2) NOT NULL,
				currency CHAR(3) NOT NULL DEFAULT 'EUR',
				incurred_on DATE NOT NULL,
				supplier VARCHAR(190) NULL,
				reference VARCHAR(100) NULL,
				payment_method VARCHAR(60) NULL,
				notes TEXT NULL,
				created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_id (vehicle_id),
				KEY cost_type (cost_type),
				KEY incurred_on (incurred_on)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}locations (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				address VARCHAR(255) NULL,
				one_way_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
				latitude DECIMAL(10,7) NULL,
				longitude DECIMAL(10,7) NULL,
				description TEXT NULL,
				dropoffs TEXT NULL,
				address_required TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}taxes (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(100) NOT NULL,
				rate DECIMAL(5,2) NOT NULL DEFAULT 0,
				is_default TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}restrictions (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				date_from DATE NOT NULL,
				date_to DATE NOT NULL,
				min_days INT UNSIGNED NOT NULL DEFAULT 0,
				max_days INT UNSIGNED NOT NULL DEFAULT 0,
				vehicle_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_id (vehicle_id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}extras (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				price DECIMAL(10,2) NOT NULL DEFAULT 0,
				price_type VARCHAR(10) NOT NULL DEFAULT 'per_day',
				tax_rate DECIMAL(5,2) NULL,
				is_fee TINYINT(1) NOT NULL DEFAULT 0,
				max_price DECIMAL(10,2) NULL,
				mandatory TINYINT(1) NOT NULL DEFAULT 0,
				vehicles TEXT NULL,
				image_id BIGINT(20) UNSIGNED NULL,
				multiple TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}seasons (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				date_from DATE NOT NULL,
				date_to DATE NOT NULL,
				adjustment DECIMAL(6,2) NOT NULL DEFAULT 0,
				vehicle_ids VARCHAR(1000) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}price_types (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				mode VARCHAR(10) NOT NULL DEFAULT 'percent',
				amount DECIMAL(10,2) NOT NULL DEFAULT 0,
				is_default TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}discounts (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				min_days INT UNSIGNED NOT NULL DEFAULT 0,
				percent DECIMAL(5,2) NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}customers (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				email VARCHAR(190) NULL,
				phone VARCHAR(40) NULL,
				nif VARCHAR(30) NULL,
				address VARCHAR(255) NULL,
				country VARCHAR(80) NULL,
				birth_date DATE NULL,
				id_document VARCHAR(60) NULL,
				id_document_expiry DATE NULL,
				id_document_issuer VARCHAR(120) NULL,
				birth_place VARCHAR(120) NULL,
				license_number VARCHAR(60) NULL,
				license_issue_date DATE NULL,
				license_expiry DATE NULL,
				notes TEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY email (email)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}maintenance (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				vehicle_id BIGINT(20) UNSIGNED NOT NULL,
				type VARCHAR(20) NOT NULL DEFAULT 'service',
				title VARCHAR(190) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
				date_from DATETIME NOT NULL,
				date_to DATETIME NULL,
				mileage INT UNSIGNED NULL,
				cost DECIMAL(10,2) NOT NULL DEFAULT 0,
				paid TINYINT(1) NOT NULL DEFAULT 1,
				supplier VARCHAR(190) NULL,
				notes TEXT NULL,
				blocks TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_id (vehicle_id),
				KEY date_from (date_from)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}documents (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				entity_type VARCHAR(20) NOT NULL,
				entity_id BIGINT(20) UNSIGNED NOT NULL,
				file VARCHAR(255) NOT NULL,
				original_name VARCHAR(255) NOT NULL,
				mime VARCHAR(100) NOT NULL,
				size BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				label VARCHAR(190) NULL,
				category VARCHAR(30) NOT NULL DEFAULT 'other',
				uploaded_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY entity (entity_type, entity_id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}damages (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				vehicle_id BIGINT(20) UNSIGNED NOT NULL,
				booking_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				kind VARCHAR(20) NOT NULL DEFAULT 'damage',
				title VARCHAR(190) NOT NULL,
				description TEXT NULL,
				area VARCHAR(20) NOT NULL DEFAULT 'other',
				severity VARCHAR(20) NOT NULL DEFAULT 'minor',
				status VARCHAR(20) NOT NULL DEFAULT 'open',
				cost_estimate DECIMAL(10,2) NOT NULL DEFAULT 0,
				charged_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
				reported_at DATETIME NOT NULL,
				reported_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY vehicle_id (vehicle_id),
				KEY booking_id (booking_id)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}partners (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				code VARCHAR(40) NOT NULL,
				type VARCHAR(20) NOT NULL DEFAULT 'other',
				contact_name VARCHAR(190) NULL,
				email VARCHAR(190) NULL,
				phone VARCHAR(40) NULL,
				nif VARCHAR(30) NULL,
				commission_type VARCHAR(10) NOT NULL DEFAULT 'percent',
				commission_value DECIMAL(10,2) NOT NULL DEFAULT 0,
				commission_base VARCHAR(10) NOT NULL DEFAULT 'net',
				commission_extras TINYINT(1) NOT NULL DEFAULT 1,
				prepaid_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
				active TINYINT(1) NOT NULL DEFAULT 1,
				api_key_prefix CHAR(8) NULL,
				api_key_hash CHAR(64) NULL,
				notes TEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code (code),
				KEY api_key_prefix (api_key_prefix)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}invoices (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				booking_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				customer_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				provider VARCHAR(30) NOT NULL,
				doc_type VARCHAR(20) NOT NULL,
				status VARCHAR(20) NOT NULL,
				number VARCHAR(60) NULL,
				external_id VARCHAR(60) NULL,
				permalink VARCHAR(500) NULL,
				related_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				total DECIMAL(12,2) NOT NULL DEFAULT 0,
				tax DECIMAL(12,2) NOT NULL DEFAULT 0,
				currency CHAR(3) NOT NULL DEFAULT 'EUR',
				data LONGTEXT NULL,
				error TEXT NULL,
				document_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				issued_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY booking_id (booking_id),
				KEY status (status),
				KEY issued_at (issued_at)
			) $charset_collate;"
		);

		dbDelta(
			"CREATE TABLE {$prefix}coupons (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				code VARCHAR(40) NOT NULL,
				type VARCHAR(10) NOT NULL DEFAULT 'percent',
				value DECIMAL(10,2) NOT NULL DEFAULT 0,
				valid_from DATE NULL,
				valid_to DATE NULL,
				min_days INT UNSIGNED NOT NULL DEFAULT 0,
				max_uses INT UNSIGNED NOT NULL DEFAULT 0,
				used INT UNSIGNED NOT NULL DEFAULT 0,
				partner_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				applies_to VARCHAR(10) NOT NULL DEFAULT 'booking',
				active TINYINT(1) NOT NULL DEFAULT 1,
				notes VARCHAR(255) NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code (code)
			) $charset_collate;"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );

		\DriveBook\Services\Customers::backfill();
	}
}
