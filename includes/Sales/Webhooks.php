<?php
/**
 * Sends lead events to an address the site owner sets, signed so the receiver can trust them.
 *
 * @package AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Webhooks {
	public const OPTION     = 'ace_sales_webhook';
	public const LOG_OPTION = 'ace_sales_webhook_log';
	public const SEND_HOOK  = 'ace_sales_webhook_send';
	private const ATTEMPTS  = 4;

	public function register(): void {
		add_action( 'ace_sales_lead_raised', array( $this, 'on_raised' ), 20, 1 );
		add_action( 'ace_sales_lead_updated', array( $this, 'on_updated' ), 20, 1 );
		add_action( self::SEND_HOOK, array( $this, 'deliver' ), 10, 3 );
	}

	/** @return array{url:string,secret:string} */
	public static function settings(): array {
		$saved = get_option( self::OPTION );
		return array(
			'url'    => is_array( $saved ) ? (string) ( $saved['url'] ?? '' ) : '',
			'secret' => is_array( $saved ) ? (string) ( $saved['secret'] ?? '' ) : '',
		);
	}

	/** Save the address. A secret is made the first time and kept unless a new one is asked for. */
	public static function save( array $data ): array {
		$had    = self::settings();
		$url    = esc_url_raw( trim( (string) ( $data['url'] ?? '' ) ), array( 'https', 'http' ) );
		$secret = $had['secret'];
		if ( '' === $secret || ! empty( $data['new_secret'] ) ) {
			$secret = wp_generate_password( 40, false );
		}
		update_option( self::OPTION, array( 'url' => $url, 'secret' => $secret ), false );
		return self::settings();
	}

	/** @return array<int,array<string,mixed>> Newest first. */
	public static function log(): array {
		$log = get_option( self::LOG_OPTION );
		return is_array( $log ) ? $log : array();
	}

	/** @param array<string,mixed> $row Lead row. */
	public function on_raised( $row ): void {
		// A weak match is not sent on until someone has checked it; their update then goes out as usual.
		if ( false !== strpos( (string) ( $row['reasons'] ?? '' ), LeadRouter::REVIEW ) ) {
			return;
		}
		$this->queue( 'lead.created', (int) ( $row['id'] ?? 0 ) );
	}

	/** @param array<string,mixed> $row Lead row. */
	public function on_updated( $row ): void {
		$this->queue( 'lead.updated', (int) ( $row['id'] ?? 0 ) );
	}

	private function queue( string $event, int $lead_id, int $attempt = 1, int $delay = 0 ): void {
		if ( $lead_id && '' !== self::settings()['url'] ) {
			// Sent from cron so a slow receiver never holds up a customer or a salesperson.
			wp_schedule_single_event( time() + $delay, self::SEND_HOOK, array( $event, $lead_id, $attempt ) );
		}
	}

	public function deliver( string $event, int $lead_id, int $attempt = 1 ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'sales_leads' ) . ' WHERE id = %d', $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			return;
		}
		$people = ( new SalesRepository() )->people();
		$result = self::send( $event, LeadRouter::shape( $row, $people ), $attempt );
		if ( ! $result['ok'] && $attempt < self::ATTEMPTS ) {
			$this->queue( $event, $lead_id, $attempt + 1, 5 * MINUTE_IN_SECONDS * $attempt * $attempt );
		}
	}

	/**
	 * Post one event now and record what happened.
	 *
	 * @param array<string,mixed> $lead Lead in its public shape.
	 * @return array<string,mixed> The log entry.
	 */
	public static function send( string $event, array $lead, int $attempt = 1 ): array {
		$settings = self::settings();
		$entry    = array( 'at' => current_time( 'mysql', true ), 'event' => $event, 'lead' => (int) ( $lead['id'] ?? 0 ), 'attempt' => $attempt, 'ok' => false, 'status' => 0, 'error' => '' );
		if ( '' === $settings['url'] ) {
			$entry['error'] = 'No address set.';
			return $entry;
		}
		$time = time();
		$body = wp_json_encode( array( 'event' => $event, 'sent_at' => gmdate( 'c', $time ), 'site' => home_url(), 'lead' => $lead ) );
		// wp_safe_remote_post refuses private and loopback addresses, so this cannot be pointed at the server's own network.
		$response = wp_safe_remote_post(
			$settings['url'],
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'X-ACE-Event'     => $event,
					'X-ACE-Timestamp' => (string) $time,
					'X-ACE-Signature' => 'sha256=' . hash_hmac( 'sha256', $time . '.' . $body, $settings['secret'] ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			$entry['error'] = $response->get_error_message();
		} else {
			$entry['status'] = (int) wp_remote_retrieve_response_code( $response );
			$entry['ok']     = $entry['status'] >= 200 && $entry['status'] < 300;
		}
		$log = self::log();
		array_unshift( $log, $entry );
		update_option( self::LOG_OPTION, array_slice( $log, 0, 20 ), false );
		return $entry;
	}
}
