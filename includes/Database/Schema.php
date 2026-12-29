<?php
/**
 * Schema manager.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Database;

defined( 'ABSPATH' ) || exit;

final class Schema {
	public const SCHEMA_VERSION        = '0.1.26';
	public const SCHEMA_VERSION_OPTION = 'ace_schema_version';

	/**
	 * Install tables.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$tables  = array();

		$tables[] = 'CREATE TABLE ' . self::table_name( 'sessions' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_uuid VARCHAR(64) NOT NULL,
			visitor_uuid VARCHAR(64) NULL,
			first_seen DATETIME NOT NULL,
			last_seen DATETIME NOT NULL,
			first_url TEXT NULL,
			landing_path VARCHAR(255) NULL,
			referrer TEXT NULL,
			utm_source VARCHAR(100) NULL,
			utm_medium VARCHAR(100) NULL,
			utm_campaign VARCHAR(150) NULL,
			utm_term VARCHAR(150) NULL,
			utm_content VARCHAR(150) NULL,
			user_agent TEXT NULL,
			browser_hash CHAR(64) NULL,
			ip_hash CHAR(64) NULL,
			ip_raw VARBINARY(128) NULL,
			ip_raw_expires_at DATETIME NULL,
			country_code VARCHAR(8) NULL,
			region VARCHAR(100) NULL,
			city VARCHAR(100) NULL,
			asn VARCHAR(50) NULL,
			isp VARCHAR(255) NULL,
			company_id BIGINT UNSIGNED NULL,
			company_confidence VARCHAR(20) DEFAULT 'unknown',
			is_bot TINYINT(1) DEFAULT 0,
			ignored TINYINT(1) DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_uuid (session_uuid),
			KEY visitor_uuid (visitor_uuid),
			KEY first_seen (first_seen),
			KEY last_seen (last_seen),
			KEY ip_hash (ip_hash),
			KEY company_id (company_id),
			KEY is_bot (is_bot),
			KEY company_confidence (company_confidence),
			KEY ip_raw_expires_at (ip_raw_expires_at)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'events' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_uuid CHAR(36) NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			event_type VARCHAR(50) NOT NULL,
			event_name VARCHAR(100) NULL,
			url TEXT NULL,
			path VARCHAR(255) NULL,
			page_title TEXT NULL,
			post_id BIGINT UNSIGNED NULL,
			post_type VARCHAR(50) NULL,
			taxonomy_context TEXT NULL,
			product_area VARCHAR(150) NULL,
			brand_context VARCHAR(150) NULL,
			number_id BIGINT UNSIGNED NULL,
			metadata LONGTEXT NULL,
			occurred_at DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_uuid (event_uuid),
			KEY session_id (session_id),
			KEY event_type (event_type),
			KEY occurred_at (occurred_at),
			KEY post_id (post_id),
			KEY number_id (number_id),
			KEY event_type_occurred (event_type, occurred_at),
			KEY session_event_type (session_id, event_type)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'companies' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(255) NOT NULL,
			domain VARCHAR(255) NULL,
			type VARCHAR(100) NULL,
			country_code VARCHAR(8) NULL,
			source_provider VARCHAR(100) NULL,
			source_payload LONGTEXT NULL,
			confidence VARCHAR(20) DEFAULT 'unknown',
			profile LONGTEXT NULL,
			profiled_at DATETIME NULL,
			first_seen DATETIME NULL,
			last_seen DATETIME NULL,
			total_sessions BIGINT UNSIGNED DEFAULT 0,
			total_events BIGINT UNSIGNED DEFAULT 0,
			total_calls BIGINT UNSIGNED DEFAULT 0,
			ignored TINYINT(1) DEFAULT 0,
			notes TEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY name (name),
			KEY domain (domain),
			KEY type (type),
			KEY last_seen (last_seen),
			KEY ignored (ignored)
		) {$collate};";

		// First-party addresses stay separate from company identity and IP caches.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'business_addresses' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			company_id BIGINT UNSIGNED NOT NULL,
			line_1 VARCHAR(255) NOT NULL,
			line_2 VARCHAR(255) NULL,
			city VARCHAR(150) NULL,
			region VARCHAR(150) NULL,
			postcode VARCHAR(32) NOT NULL,
			country_code VARCHAR(2) NOT NULL,
			source VARCHAR(32) NOT NULL,
			source_record VARCHAR(100) NULL,
			source_email_hash CHAR(64) NULL,
			captured_at DATETIME NOT NULL,
			public_premises TINYINT(1) NOT NULL DEFAULT 0,
			verified_by BIGINT UNSIGNED NULL,
			verified_at DATETIME NULL,
			place_id VARCHAR(255) NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY company_id (company_id),
			KEY source_record (source, source_record),
			KEY source_email_hash (source_email_hash)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'numbers' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			label VARCHAR(150) NOT NULL,
			display_number VARCHAR(50) NOT NULL,
			e164_number VARCHAR(50) NOT NULL,
			source_type VARCHAR(50) NOT NULL,
			source_value VARCHAR(255) NULL,
			page_match_type VARCHAR(50) NULL,
			page_match_value VARCHAR(255) NULL,
			campaign_match VARCHAR(255) NULL,
			amazon_connect_phone_number_id VARCHAR(255) NULL,
			amazon_connect_contact_flow_id VARCHAR(255) NULL,
			is_default TINYINT(1) DEFAULT 0,
			is_active TINYINT(1) DEFAULT 1,
			priority INT DEFAULT 10,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY source_type (source_type),
			KEY e164_number (e164_number),
			KEY is_default (is_default),
			KEY is_active (is_active),
			KEY priority (priority)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'calls' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			call_uuid CHAR(36) NOT NULL,
			amazon_contact_id VARCHAR(255) NULL,
			number_id BIGINT UNSIGNED NULL,
			called_number VARCHAR(50) NULL,
			caller_number_hash CHAR(64) NULL,
			caller_number_raw VARBINARY(128) NULL,
			caller_number_expires_at DATETIME NULL,
			started_at DATETIME NOT NULL,
			ended_at DATETIME NULL,
			duration_seconds INT NULL,
			direction VARCHAR(20) DEFAULT 'inbound',
			status VARCHAR(50) NULL,
			queue_name VARCHAR(150) NULL,
			agent_name VARCHAR(150) NULL,
			matched_session_id BIGINT UNSIGNED NULL,
			matched_company_id BIGINT UNSIGNED NULL,
			match_confidence VARCHAR(20) DEFAULT 'unknown',
			attributes LONGTEXT NULL,
			notes TEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY call_uuid (call_uuid),
			KEY amazon_contact_id (amazon_contact_id),
			KEY number_id (number_id),
			KEY started_at (started_at),
			KEY matched_session_id (matched_session_id),
			KEY matched_company_id (matched_company_id),
			KEY status (status),
			KEY caller_number_expires_at (caller_number_expires_at)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'enrichment_cache' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			ip_hash CHAR(64) NOT NULL,
			provider VARCHAR(100) NOT NULL,
			response LONGTEXT NULL,
			company_name VARCHAR(255) NULL,
			company_domain VARCHAR(255) NULL,
			company_type VARCHAR(100) NULL,
			asn VARCHAR(50) NULL,
			isp VARCHAR(255) NULL,
			confidence VARCHAR(20) DEFAULT 'unknown',
			expires_at DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY provider_ip_hash (provider, ip_hash),
			KEY expires_at (expires_at),
			KEY company_name (company_name)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'chat_conversations' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_uuid VARCHAR(64) NOT NULL,
			session_id BIGINT UNSIGNED NULL,
			session_uuid VARCHAR(64) NULL,
			visitor_uuid VARCHAR(64) NULL,
			company_id BIGINT UNSIGNED NULL,
			page_url TEXT NULL,
			page_title TEXT NULL,
			provider VARCHAR(50) NOT NULL DEFAULT 'openai',
			model VARCHAR(100) NULL,
			message_count BIGINT UNSIGNED DEFAULT 0,
			user_message_count BIGINT UNSIGNED DEFAULT 0,
			assistant_message_count BIGINT UNSIGNED DEFAULT 0,
			operator_message_count BIGINT UNSIGNED DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'open',
			commercial_status VARCHAR(20) NOT NULL DEFAULT 'new',
			commercial_outcome VARCHAR(30) NULL,
			priority VARCHAR(20) NOT NULL DEFAULT 'normal',
			owner_user_id BIGINT UNSIGNED NULL,
			handover_requested TINYINT(1) DEFAULT 0,
			handover_requested_at DATETIME NULL,
			follow_up_requested TINYINT(1) DEFAULT 0,
			follow_up_at DATETIME NULL,
			contact_name VARCHAR(150) NULL,
			contact_email VARCHAR(190) NULL,
			contact_phone VARCHAR(50) NULL,
			contact_company VARCHAR(190) NULL,
			contact_role VARCHAR(150) NULL,
			lead_summary TEXT NULL,
			company_prompted_at DATETIME NULL,
			contact_prompted_at DATETIME NULL,
			contact_captured_at DATETIME NULL,
			internal_notes TEXT NULL,
			handover_enabled TINYINT(1) DEFAULT 0,
			started_at DATETIME NOT NULL,
			last_message_at DATETIME NOT NULL,
			ended_at DATETIME NULL,
			ended_by VARCHAR(20) NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY conversation_uuid (conversation_uuid),
			KEY session_id (session_id),
			KEY company_id (company_id),
			KEY last_message_at (last_message_at),
			KEY provider (provider),
			KEY owner_user_id (owner_user_id),
			KEY model (model),
			KEY status (status),
			KEY commercial_status (commercial_status),
			KEY commercial_outcome (commercial_outcome),
			KEY priority (priority),
			KEY handover_requested (handover_requested),
			KEY handover_requested_at (handover_requested_at),
			KEY follow_up_requested (follow_up_requested),
			KEY follow_up_at (follow_up_at)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'ip_company_memory' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			ip_hash CHAR(64) NOT NULL,
			company_id BIGINT UNSIGNED NULL,
			company_name VARCHAR(255) NOT NULL,
			company_domain VARCHAR(255) NULL,
			contact_name VARCHAR(150) NULL,
			contact_email VARCHAR(190) NULL,
			contact_phone VARCHAR(50) NULL,
			contact_role VARCHAR(150) NULL,
			source VARCHAR(50) NOT NULL DEFAULT 'chat',
			confidence VARCHAR(20) DEFAULT 'likely',
			evidence LONGTEXT NULL,
			first_seen DATETIME NOT NULL,
			last_seen DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY ip_hash (ip_hash),
			KEY company_id (company_id),
			KEY company_name (company_name),
			KEY confidence (confidence),
			KEY last_seen (last_seen)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'basket_recovery' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			token CHAR(32) NOT NULL,
			session_key VARCHAR(64) NOT NULL,
			email VARCHAR(190) NULL,
			email_hash CHAR(64) NOT NULL,
			cart LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			sent_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			UNIQUE KEY session_key (session_key),
			KEY email_hash (email_hash),
			KEY status (status),
			KEY updated_at (updated_at)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'basket_events' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			basket_id BIGINT UNSIGNED NOT NULL,
			event VARCHAR(40) NOT NULL,
			source VARCHAR(40) NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY basket_event (basket_id, event),
			KEY event_created (event, created_at)
		) {$collate};";

		// Salespeople and the areas they cover, for routing leads by postcode and product.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'sales_people' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NULL,
			name VARCHAR(150) NOT NULL,
			email VARCHAR(190) NULL,
			phone VARCHAR(50) NULL,
			product_groups TEXT NULL,
			brands TEXT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'available',
			away_until DATE NULL,
			settings TEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'sales_territories' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(150) NOT NULL,
			country_code VARCHAR(2) NOT NULL DEFAULT 'GB',
			prefixes LONGTEXT NULL,
			geometry LONGTEXT NULL,
			assignments TEXT NULL,
			priority INT NOT NULL DEFAULT 0,
			enabled TINYINT(1) NOT NULL DEFAULT 1,
			source VARCHAR(32) NOT NULL DEFAULT 'manual',
			source_ref VARCHAR(100) NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY country_code (country_code),
			KEY source_ref (source, source_ref)
		) {$collate};";

		// Whether a company match proved right or wrong. match_key keeps one verdict per source, visit and company.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'match_verdicts' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			match_key VARCHAR(64) NOT NULL,
			verdict VARCHAR(8) NOT NULL,
			verdict_source VARCHAR(16) NOT NULL,
			note_code VARCHAR(32) NOT NULL DEFAULT '',
			provider VARCHAR(100) NOT NULL,
			certainty VARCHAR(20) NOT NULL DEFAULT 'unknown',
			lead_id BIGINT UNSIGNED NULL,
			user_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY match_key (match_key),
			KEY lead_id (lead_id),
			KEY created_at (created_at)
		) {$collate};";

		// Leads passed to salespeople. source plus source_ref stops the same form, order or visit being raised twice.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'sales_leads' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kind VARCHAR(8) NOT NULL DEFAULT 'hot',
			source VARCHAR(16) NOT NULL,
			source_ref VARCHAR(100) NOT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'new',
			person_id BIGINT UNSIGNED NULL,
			territory_id BIGINT UNSIGNED NULL,
			route_reason VARCHAR(32) NULL,
			company_id BIGINT UNSIGNED NULL,
			session_id BIGINT UNSIGNED NULL,
			order_id BIGINT UNSIGNED NULL,
			postcode VARCHAR(32) NULL,
			product_group VARCHAR(64) NULL,
			brand VARCHAR(64) NULL,
			contact_name VARCHAR(190) NULL,
			contact_email VARCHAR(190) NULL,
			contact_phone VARCHAR(64) NULL,
			contact_company VARCHAR(190) NULL,
			summary TEXT NULL,
			reasons TEXT NULL,
			item_count INT UNSIGNED NOT NULL DEFAULT 0,
			order_total DECIMAL(12,2) NOT NULL DEFAULT 0,
			website_introduction TINYINT(1) NOT NULL DEFAULT 0,
			existing_client TINYINT(1) NOT NULL DEFAULT 0,
			notified_at DATETIME NULL,
			digest_sent_at DATETIME NULL,
			contacted_at DATETIME NULL,
			reminded_at DATETIME NULL,
			escalated_at DATETIME NULL,
			outcome VARCHAR(8) NULL,
			notes LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_ref (source, source_ref),
			KEY person_status (person_id, status),
			KEY created_at (created_at)
		) {$collate};";

		// main_id joins this company to another account. Nothing else is changed, so clearing it undoes the join.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'accounts' ) . " (
			company_id BIGINT UNSIGNED NOT NULL,
			main_id BIGINT UNSIGNED NULL,
			owner_id BIGINT UNSIGNED NULL,
			next_step VARCHAR(255) NULL,
			next_on DATE NULL,
			joined_by BIGINT UNSIGNED NULL,
			joined_at DATETIME NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (company_id),
			KEY main_id (main_id),
			KEY owner_id (owner_id)
		) {$collate};";

		// People added to an account by hand, and roles typed in. Everyone else is read from leads, forms, chats and orders.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'contacts' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			company_id BIGINT UNSIGNED NOT NULL,
			name VARCHAR(150) NOT NULL DEFAULT '',
			role VARCHAR(100) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			phone VARCHAR(50) NOT NULL DEFAULT '',
			added_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY company_id (company_id),
			KEY email (email)
		) {$collate};";

		// Pairs of companies somebody has said are not the same.
		$tables[] = 'CREATE TABLE ' . self::table_name( 'account_pairs' ) . " (
			low_id BIGINT UNSIGNED NOT NULL,
			high_id BIGINT UNSIGNED NOT NULL,
			decided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			decided_at DATETIME NOT NULL,
			PRIMARY KEY  (low_id, high_id)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'prospect_marks' ) . " (
			ref VARCHAR(80) NOT NULL,
			status VARCHAR(16) NOT NULL,
			name VARCHAR(190) NOT NULL,
			lead_id BIGINT UNSIGNED NULL,
			marked_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			marked_at DATETIME NOT NULL,
			PRIMARY KEY  (ref),
			KEY status (status, marked_at)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'form_submissions' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id BIGINT UNSIGNED NULL,
			company_id BIGINT UNSIGNED NULL,
			form_key VARCHAR(190) NULL,
			page_url TEXT NULL,
			contact_name VARCHAR(150) NULL,
			contact_email VARCHAR(190) NULL,
			contact_phone VARCHAR(50) NULL,
			contact_company VARCHAR(255) NULL,
			fields LONGTEXT NULL,
			form_id VARCHAR(36) NULL,
			source_entry_id BIGINT UNSIGNED NULL,
			details LONGTEXT NULL,
			mail_sent TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY session_id (session_id),
			KEY company_id (company_id),
			KEY contact_email (contact_email),
			KEY form_id (form_id),
			UNIQUE KEY source_entry_id (source_entry_id),
			KEY created_at (created_at)
		) {$collate};";

		$tables[] = 'CREATE TABLE ' . self::table_name( 'chat_messages' ) . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NULL,
			company_id BIGINT UNSIGNED NULL,
			message_role VARCHAR(20) NOT NULL,
			message_text LONGTEXT NULL,
			sources LONGTEXT NULL,
			model VARCHAR(100) NULL,
			operator_user_id BIGINT UNSIGNED NULL,
			author_name VARCHAR(150) NULL,
			author_avatar_url TEXT NULL,
			is_error TINYINT(1) DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY conversation_id (conversation_id),
			KEY session_id (session_id),
			KEY company_id (company_id),
			KEY message_role (message_role),
			KEY operator_user_id (operator_user_id),
			KEY created_at (created_at),
			KEY conversation_role (conversation_id, message_role)
		) {$collate};";

		foreach ( $tables as $table_sql ) {
			dbDelta( $table_sql );
		}

		// dbDelta does not reliably widen existing CHAR columns to VARCHAR on
		// MySQL, so force the visitor/session/conversation id columns explicitly.
		self::ensure_uuid_column_widths();

		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Ensure the id columns are wide enough for any client-supplied identifier.
	 *
	 * Older installs created these as CHAR(36); a longer cookie value then made
	 * the INSERT fail. dbDelta will not always apply the type change, so this
	 * runs an idempotent ALTER for any column not already at least VARCHAR(64).
	 *
	 * @return void
	 */
	private static function ensure_uuid_column_widths(): void {
		global $wpdb;

		$targets = array(
			$wpdb->prefix . 'ace_sessions'           => array(
				'session_uuid' => 'VARCHAR(64) NOT NULL',
				'visitor_uuid' => 'VARCHAR(64) NULL',
			),
			$wpdb->prefix . 'ace_chat_conversations' => array(
				'conversation_uuid' => 'VARCHAR(64) NOT NULL',
				'session_uuid'      => 'VARCHAR(64) NULL',
				'visitor_uuid'      => 'VARCHAR(64) NULL',
			),
		);

		foreach ( $targets as $table => $columns ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;
			}

			foreach ( $columns as $column => $definition ) {
				$type = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
						$table,
						$column
					)
				);

				if ( null === $type ) {
					continue;
				}

				if ( preg_match( '/^varchar\((\d+)\)/i', (string) $type, $matches ) && (int) $matches[1] >= 64 ) {
					continue;
				}

				// Table and column names come from internal constants, not user input.
				$wpdb->query( "ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` {$definition}" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
	}

	/**
	 * Drop plugin tables.
	 *
	 * @return void
	 */
	public static function drop_tables(): void {
		global $wpdb;

		foreach ( self::tables() as $table_name ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Get all table names.
	 *
	 * @return array<int, string>
	 */
	public static function tables(): array {
		return array(
			self::table_name( 'sessions' ),
			self::table_name( 'events' ),
			self::table_name( 'companies' ),
			self::table_name( 'business_addresses' ),
			self::table_name( 'numbers' ),
			self::table_name( 'calls' ),
			self::table_name( 'enrichment_cache' ),
			self::table_name( 'chat_conversations' ),
			self::table_name( 'chat_messages' ),
			self::table_name( 'ip_company_memory' ),
			self::table_name( 'form_submissions' ),
			self::table_name( 'basket_recovery' ),
			self::table_name( 'basket_events' ),
			self::table_name( 'sales_people' ),
			self::table_name( 'sales_territories' ),
			self::table_name( 'sales_leads' ),
			self::table_name( 'match_verdicts' ),
			self::table_name( 'prospect_marks' ),
			self::table_name( 'accounts' ),
			self::table_name( 'account_pairs' ),
			self::table_name( 'contacts' ),
		);
	}

	/**
	 * Get a table name.
	 *
	 * @param string $suffix Table suffix.
	 * @return string
	 */
	public static function table_name( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . 'ace_' . $suffix;
	}
}
