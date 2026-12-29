<?php
/**
 * Privacy helper methods.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Tracking;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Database\Repositories\BusinessAddressRepository;
use ACE\AdaptiveCustomerEngagement\Settings;

defined( 'ABSPATH' ) || exit;

final class Privacy {
	/** Register captured forms with WordPress personal-data export. */
	public function register_form_exporter( array $exporters ): array {
		$exporters['ace-engagement-forms'] = array(
			'exporter_friendly_name' => __( 'Customer Engagement form submissions', 'adaptive-customer-engagement' ),
			'callback' => array( $this, 'export_forms' ),
		);
		$exporters['ace-engagement-business-addresses'] = array( 'exporter_friendly_name' => __( 'Customer Engagement captured addresses', 'adaptive-customer-engagement' ), 'callback' => array( $this, 'export_addresses' ) );
		$exporters['ace-engagement-leads'] = array( 'exporter_friendly_name' => __( 'Customer Engagement sales leads', 'adaptive-customer-engagement' ), 'callback' => array( $this, 'export_leads' ) );
		$exporters['ace-engagement-contacts'] = array( 'exporter_friendly_name' => __( 'Customer Engagement account contacts', 'adaptive-customer-engagement' ), 'callback' => array( $this, 'export_contacts' ) );
		return $exporters;
	}

	/** Register captured forms with WordPress personal-data erasure. */
	public function register_form_eraser( array $erasers ): array {
		$erasers['ace-engagement-forms'] = array(
			'eraser_friendly_name' => __( 'Customer Engagement form submissions', 'adaptive-customer-engagement' ),
			'callback' => array( $this, 'erase_forms' ),
		);
		$erasers['ace-engagement-business-addresses'] = array( 'eraser_friendly_name' => __( 'Customer Engagement captured addresses', 'adaptive-customer-engagement' ), 'callback' => array( $this, 'erase_addresses' ) );
		$erasers['ace-engagement-leads'] = array( 'eraser_friendly_name' => __( 'Customer Engagement sales leads', 'adaptive-customer-engagement' ), 'callback' => array( $this, 'erase_leads' ) );
		$erasers['ace-engagement-contacts'] = array( 'eraser_friendly_name' => __( 'Customer Engagement account contacts', 'adaptive-customer-engagement' ), 'callback' => array( $this, 'erase_contacts' ) );
		return $erasers;
	}

	/** Export sales leads made from this person's enquiries and orders. */
	public function export_leads( string $email, int $page = 1 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, created_at, contact_name, contact_email, contact_phone, contact_company, postcode, summary FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE contact_email = %s ORDER BY id LIMIT 100 OFFSET %d', sanitize_email( $email ), ( max( 1, $page ) - 1 ) * 100 ), ARRAY_A ) ?: array();
		$names = array( 'created_at' => __( 'Received', 'adaptive-customer-engagement' ), 'contact_name' => __( 'Name', 'adaptive-customer-engagement' ), 'contact_email' => __( 'Email', 'adaptive-customer-engagement' ), 'contact_phone' => __( 'Phone', 'adaptive-customer-engagement' ), 'contact_company' => __( 'Company', 'adaptive-customer-engagement' ), 'postcode' => __( 'Postcode', 'adaptive-customer-engagement' ), 'summary' => __( 'Summary', 'adaptive-customer-engagement' ) );
		$data  = array();
		foreach ( $rows as $row ) {
			$items = array();
			foreach ( $names as $key => $name ) {
				$items[] = array( 'name' => $name, 'value' => (string) $row[ $key ] );
			}
			$data[] = array( 'group_id' => 'ace-engagement-leads', 'group_label' => __( 'Customer Engagement sales leads', 'adaptive-customer-engagement' ), 'item_id' => 'ace-engagement-lead-' . $row['id'], 'data' => $items );
		}
		return array( 'data' => $data, 'done' => count( $rows ) < 100 );
	}

	/** Remove sales leads made from this person's enquiries and orders. */
	public function erase_leads( string $email, int $page = 1 ): array {
		global $wpdb;
		$gone = sanitize_email( $email ) ? (int) $wpdb->delete( Schema::table_name( 'sales_leads' ), array( 'contact_email' => sanitize_email( $email ) ) ) : 0;
		return array( 'items_removed' => $gone > 0, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	/** Export this person's details where somebody added them to a company account. */
	public function export_contacts( string $email, int $page = 1 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, role, email, phone, created_at FROM ' . Schema::table_name( 'contacts' ) . " WHERE email = %s AND email <> '' ORDER BY id LIMIT 100 OFFSET %d", sanitize_email( $email ), ( max( 1, $page ) - 1 ) * 100 ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$names = array( 'name' => __( 'Name', 'adaptive-customer-engagement' ), 'role' => __( 'Role', 'adaptive-customer-engagement' ), 'email' => __( 'Email', 'adaptive-customer-engagement' ), 'phone' => __( 'Phone', 'adaptive-customer-engagement' ), 'created_at' => __( 'Added', 'adaptive-customer-engagement' ) );
		$data  = array();
		foreach ( $rows as $row ) {
			$items = array();
			foreach ( $names as $key => $name ) {
				$items[] = array( 'name' => $name, 'value' => (string) $row[ $key ] );
			}
			$data[] = array( 'group_id' => 'ace-engagement-contacts', 'group_label' => __( 'Customer Engagement account contacts', 'adaptive-customer-engagement' ), 'item_id' => 'ace-engagement-contact-' . $row['id'], 'data' => $items );
		}
		return array( 'data' => $data, 'done' => count( $rows ) < 100 );
	}

	/** Remove this person from any company account they were added to. */
	public function erase_contacts( string $email, int $page = 1 ): array {
		global $wpdb;
		$gone = sanitize_email( $email ) ? (int) $wpdb->delete( Schema::table_name( 'contacts' ), array( 'email' => sanitize_email( $email ) ) ) : 0;
		return array( 'items_removed' => $gone > 0, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	/** Export copies tied to the requesting form or order contact. */
	public function export_addresses( string $email, int $page = 1 ): array {
		global $wpdb;
		$table = Schema::table_name( 'business_addresses' );
		$hash = BusinessAddressRepository::email_hash( $email );
		$rows = $hash ? $wpdb->get_results( $wpdb->prepare( "SELECT id,line_1,line_2,city,region,postcode,country_code,source,source_record,captured_at FROM {$table} WHERE source_email_hash = %s ORDER BY id LIMIT 100 OFFSET %d", $hash, ( max( 1, $page ) - 1 ) * 100 ), ARRAY_A ) : array();
		$data = array();
		foreach ( (array) $rows as $row ) {
			$data[] = array( 'group_id' => 'ace-engagement-business-addresses', 'group_label' => __( 'Customer Engagement captured addresses', 'adaptive-customer-engagement' ), 'item_id' => 'ace-address-' . $row['id'], 'data' => array(
				array( 'name' => __( 'Address', 'adaptive-customer-engagement' ), 'value' => implode( ', ', array_filter( array( $row['line_1'], $row['line_2'], $row['city'], $row['region'], $row['postcode'], $row['country_code'] ) ) ) ),
				array( 'name' => __( 'Source', 'adaptive-customer-engagement' ), 'value' => $row['source'] . ' #' . $row['source_record'] ),
				array( 'name' => __( 'Captured', 'adaptive-customer-engagement' ), 'value' => $row['captured_at'] ),
			) );
		}
		return array( 'data' => $data, 'done' => count( (array) $rows ) < 100 );
	}

	/** Remove address copies, including verified copies, tied to this email. */
	public function erase_addresses( string $email, int $page = 1 ): array {
		global $wpdb;
		$table = Schema::table_name( 'business_addresses' );
		$hash = BusinessAddressRepository::email_hash( $email );
		if ( ! $hash ) { return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ); }
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE source_email_hash = %s ORDER BY id LIMIT 100", $hash ) );
		$removed = false;
		$retained = false;
		foreach ( (array) $ids as $id ) {
			$deleted = $wpdb->delete( $table, array( 'id' => (int) $id ) );
			$removed = (bool) $deleted || $removed;
			$retained = ! $deleted || $retained;
		}
		return array( 'items_removed' => $removed, 'items_retained' => $retained, 'messages' => $retained ? array( __( 'One or more captured addresses could not be removed.', 'adaptive-customer-engagement' ) ) : array(), 'done' => count( (array) $ids ) < 100 );
	}

	/** Export form captures matching the supplied email address. */
	public function export_forms( string $email, int $page = 1 ): array {
		global $wpdb;
		$table = Schema::table_name( 'form_submissions' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,form_key,fields,details,created_at FROM {$table} WHERE contact_email=%s ORDER BY id LIMIT 100 OFFSET %d", sanitize_email( $email ), ( max( 1, $page ) - 1 ) * 100 ), ARRAY_A );
		$data = array();
		foreach ( (array) $rows as $row ) {
			$items = array(
				array( 'name' => __( 'Received', 'adaptive-customer-engagement' ), 'value' => $row['created_at'] ),
				array( 'name' => __( 'Form', 'adaptive-customer-engagement' ), 'value' => $row['form_key'] ),
			);
			foreach ( (array) json_decode( (string) $row['fields'], true ) as $key => $value ) {
				$items[] = array( 'name' => (string) $key, 'value' => is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
			}
			$details = json_decode( (string) ( $row['details'] ?? '' ), true );
			foreach ( array( 'notification', 'confirmation' ) as $kind ) {
				if ( ! empty( $details[ $kind ]['body'] ) ) {
					$items[] = array( 'name' => ucfirst( $kind ), 'value' => (string) $details[ $kind ]['body'] );
				}
			}
			foreach ( (array) ( $details['files'] ?? array() ) as $file ) {
				$items[] = array( 'name' => __( 'Uploaded file', 'adaptive-customer-engagement' ), 'value' => (string) ( $file['name'] ?? '' ) );
			}
			$data[] = array( 'group_id' => 'ace-engagement-forms', 'group_label' => __( 'Customer Engagement form submissions', 'adaptive-customer-engagement' ), 'item_id' => 'ace-engagement-form-' . $row['id'], 'data' => $items );
		}
		return array( 'data' => $data, 'done' => count( (array) $rows ) < 100 );
	}

	/** Erase captures and their private uploads for an email address. */
	public function erase_forms( string $email, int $page = 1 ): array {
		global $wpdb;
		$table = Schema::table_name( 'form_submissions' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,details FROM {$table} WHERE contact_email=%s ORDER BY id LIMIT 100", sanitize_email( $email ) ), ARRAY_A );
		$root = realpath( trailingslashit( wp_upload_dir()['basedir'] ) . 'ace-forms' );
		$removed = false;
		$retained = false;
		foreach ( (array) $rows as $row ) {
			$details = json_decode( (string) ( $row['details'] ?? '' ), true );
			$failed = false;
			foreach ( (array) ( $details['files'] ?? array() ) as $file ) {
				$path = is_array( $file ) ? realpath( (string) ( $file['path'] ?? '' ) ) : false;
				if ( $path && ( ! $root || 0 !== strpos( $path, $root . DIRECTORY_SEPARATOR ) ) ) {
					$failed = true;
					continue;
				}
				if ( $path ) {
					wp_delete_file( $path );
					$failed = $failed || is_file( $path );
				}
			}
			if ( $failed ) {
				$retained = true;
				continue;
			}
			$removed = (bool) $wpdb->delete( $table, array( 'id' => (int) $row['id'] ) ) || $removed;
			( new BusinessAddressRepository() )->delete_by_source( 'form_submission', (string) $row['id'] );
			/** Fires when the record behind a declared business is erased: its source and ID. */
			do_action( 'ace_business_declaration_withdrawn', 'form', (string) $row['id'] );
		}
		return array( 'items_removed' => $removed, 'items_retained' => $retained, 'messages' => $retained ? array( __( 'One or more private files could not be removed.', 'adaptive-customer-engagement' ) ) : array(), 'done' => count( (array) $rows ) < 100 );
	}
	/**
	 * Get a client IP.
	 *
	 * @return string
	 */
	public function get_client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$remote = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
		// Resolve trusted proxy headers at the web server. Hosts with a separate
		// trusted proxy resolver can override this value explicitly.
		$filtered = apply_filters( 'ace_client_ip', $remote );
		return is_string( $filtered ) && filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : '';
	}

	/**
	 * Hash an IP address.
	 *
	 * @param string $ip IP address.
	 * @return string
	 */
	public function hash_ip( string $ip ): string {
		return '' === $ip ? '' : hash( 'sha256', Settings::get_hash_salt() . '|' . $ip );
	}

	/**
	 * Hash a general value.
	 *
	 * @param string $value Value to hash.
	 * @return string
	 */
	public function hash_value( string $value ): string {
		return '' === $value ? '' : hash( 'sha256', Settings::get_hash_salt() . '|' . $value );
	}

	/**
	 * Determine whether to respect DNT.
	 *
	 * @return bool
	 */
	public function should_respect_dnt(): bool {
		$settings = Settings::get();
		$dnt      = isset( $_SERVER['HTTP_DNT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_DNT'] ) ) : '';
		$gpc      = isset( $_SERVER['HTTP_SEC_GPC'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_GPC'] ) ) : '';

		// Global Privacy Control is a legal opt-out in some places, so it is honoured whatever the Do Not Track setting says.
		return '1' === $gpc || ( ! empty( $settings['tracking']['respect_dnt'] ) && '1' === $dnt );
	}

	/**
	 * Get the raw IP expiry timestamp.
	 *
	 * @return string
	 */
	public function get_raw_ip_expiry(): string {
		$settings = Settings::get();
		$days     = max( 1, (int) $settings['privacy']['raw_ip_retention_days'] );

		return gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Get the raw caller-number expiry timestamp.
	 *
	 * @return string
	 */
	public function get_raw_phone_expiry(): string {
		$settings = Settings::get();
		$days     = max( 1, (int) $settings['privacy']['raw_phone_retention_days'] );

		return gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Determine whether an IP is private or reserved.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public function is_private_ip( string $ip ): bool {
		if ( '' === $ip ) {
			return true;
		}

		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Purge expired raw data.
	 *
	 * @return array<string, int>
	 */
	public function purge_expired_raw_data(): array {
		global $wpdb;

		$now            = current_time( 'mysql', true );
		$sessions_table = Schema::table_name( 'sessions' );
		$calls_table    = Schema::table_name( 'calls' );

		$sessions = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$sessions_table} SET ip_raw = NULL WHERE ip_raw_expires_at IS NOT NULL AND ip_raw_expires_at < %s",
				$now
			)
		);

		$calls = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$calls_table} SET caller_number_raw = NULL WHERE caller_number_expires_at IS NOT NULL AND caller_number_expires_at < %s",
				$now
			)
		);

		$deleted = $this->purge_expired_records();

		return array_merge(
			array(
				'sessions' => is_int( $sessions ) ? $sessions : 0,
				'calls'    => is_int( $calls ) ? $calls : 0,
			),
			$deleted
		);
	}

	/**
	 * Enforce retention limits by deleting expired rows, plus expired cache entries.
	 *
	 * Runs in batches so a large table never produces one long lock-heavy delete.
	 *
	 * @return array<string, int>
	 */
	public function purge_expired_records(): array {
		global $wpdb;

		$settings = Settings::get();
		$privacy  = is_array( $settings['privacy'] ?? null ) ? $settings['privacy'] : array();

		$session_days = max( 30, (int) ( $privacy['session_retention_days'] ?? 365 ) );
		$bot_days     = max( 1, (int) ( $privacy['bot_retention_days'] ?? 30 ) );
		$form_days    = max( 30, (int) ( $privacy['form_retention_days'] ?? 730 ) );

		$session_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $session_days * DAY_IN_SECONDS ) );
		$bot_cutoff     = gmdate( 'Y-m-d H:i:s', time() - ( $bot_days * DAY_IN_SECONDS ) );
		$form_cutoff    = gmdate( 'Y-m-d H:i:s', time() - ( $form_days * DAY_IN_SECONDS ) );
		$now            = current_time( 'mysql', true );

		$sessions_table   = Schema::table_name( 'sessions' );
		$events_table     = Schema::table_name( 'events' );
		$enrichment_table = Schema::table_name( 'enrichment_cache' );
		$forms_table      = Schema::table_name( 'form_submissions' );
		$addresses_table  = Schema::table_name( 'business_addresses' );
		$address_cutoff   = gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) );

		$deleted = array(
			'events_deleted'     => $this->delete_in_batches( "DELETE FROM {$events_table} WHERE occurred_at < %s", $session_cutoff ),
			'sessions_deleted'   => $this->delete_in_batches( "DELETE FROM {$sessions_table} WHERE last_seen < %s", $session_cutoff ),
			'bot_sessions_deleted' => $this->delete_in_batches( "DELETE FROM {$sessions_table} WHERE ( is_bot = 1 OR ignored = 1 ) AND last_seen < %s", $bot_cutoff ),
			'verdicts_deleted'   => $this->delete_in_batches( 'DELETE FROM ' . Schema::table_name( 'match_verdicts' ) . ' WHERE created_at < %s', $session_cutoff ),
			'enrichment_deleted' => $this->delete_in_batches( "DELETE FROM {$enrichment_table} WHERE expires_at < %s", $now ),
			'form_submissions_deleted' => $this->purge_expired_forms( $forms_table, $form_cutoff ),
			'unverified_addresses_deleted' => $this->delete_in_batches( "DELETE FROM {$addresses_table} WHERE public_premises = 0 AND captured_at < %s", $address_cutoff ),
		);

		return $deleted;
	}

	/** Remove expired captures and their private uploads in bounded batches. */
	private function purge_expired_forms( string $table, string $cutoff ): int {
		global $wpdb;
		$total = 0;
		$upload_root = realpath( trailingslashit( wp_upload_dir()['basedir'] ) . 'ace-forms' );
		for ( $batch = 0; $batch < 125; ++$batch ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,details FROM {$table} WHERE created_at < %s ORDER BY id LIMIT %d", $cutoff, 2000 ), ARRAY_A );
			if ( ! $rows ) {
				break;
			}
			$ids = array();
			foreach ( $rows as $row ) {
				$details = json_decode( (string) ( $row['details'] ?? '' ), true );
				$failed = false;
				foreach ( (array) ( $details['files'] ?? array() ) as $file ) {
					$path = is_array( $file ) ? realpath( (string) ( $file['path'] ?? '' ) ) : false;
					if ( $path && ( ! $upload_root || 0 !== strpos( $path, $upload_root . DIRECTORY_SEPARATOR ) ) ) {
						$failed = true;
						continue;
					}
					if ( $path ) {
						wp_delete_file( $path );
						$failed = $failed || is_file( $path );
					}
				}
				if ( ! $failed ) {
					$ids[] = (int) $row['id'];
				}
			}
			if ( ! $ids ) {
				break;
			}
			$removed = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ) );
			$total += $removed;
			if ( $removed > 0 ) {
				$addresses = new BusinessAddressRepository();
				foreach ( $ids as $id ) { $addresses->delete_by_source( 'form_submission', (string) $id ); }
			}
			if ( count( $rows ) < 2000 ) {
				break;
			}
		}
		return $total;
	}

	/**
	 * Run a parameterised single-table DELETE in capped batches.
	 *
	 * @param string $sql A DELETE statement ending before any LIMIT, with one %s placeholder.
	 * @param string $arg The bound argument (a cutoff timestamp).
	 * @return int Total rows deleted.
	 */
	private function delete_in_batches( string $sql, string $arg ): int {
		global $wpdb;

		$total      = 0;
		$batch_size = 2000;

		// Cap iterations so a runaway never blocks the cron run (250k rows/run).
		for ( $i = 0; $i < 125; $i++ ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a controlled internal template; $arg is bound.
			$affected = $wpdb->query( $wpdb->prepare( $sql . ' LIMIT %d', $arg, $batch_size ) );

			if ( ! is_int( $affected ) || $affected <= 0 ) {
				break;
			}

			$total += $affected;

			if ( $affected < $batch_size ) {
				break;
			}
		}

		return $total;
	}
}
