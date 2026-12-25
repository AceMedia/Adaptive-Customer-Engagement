<?php
/**
 * Chases leads nobody has answered: first the salesperson, then the manager.
 *
 * @package AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Reminders {
	public const HOOK = 'ace_sales_lead_reminders';

	/** @var SalesRepository */
	private $sales;

	/** @var LeadRouter */
	private $router;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales  = $sales ?: new SalesRepository();
		$this->router = new LeadRouter( $this->sales );
	}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'schedule' ), 31 );
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && LeadRouter::is_collecting( $this->sales ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Reminders go out in working time only, so nobody is chased at night or, unless the site says so, at the weekend. */
	public static function is_working_time( array $settings, ?\DateTimeImmutable $now = null ): bool {
		$now     = $now ?: new \DateTimeImmutable( 'now', wp_timezone() );
		$hour    = (int) $now->format( 'G' );
		$working = $hour >= 8 && $hour < 18 && ( ! empty( $settings['remind_weekends'] ) || (int) $now->format( 'N' ) < 6 );
		/** Change when reminders may be sent. */
		return (bool) apply_filters( 'ace_sales_reminder_working_time', $working, $now, $settings );
	}

	/**
	 * Send what is due.
	 *
	 * @param int|null $now Unix time, for tests.
	 * @return array{reminded:int,escalated:int,emails:int}
	 */
	public function run( $now = null ): array {
		global $wpdb;
		$now      = is_int( $now ) ? $now : time();
		$settings = LeadRouter::defaults();
		$done     = array( 'reminded' => 0, 'escalated' => 0, 'emails' => 0 );
		if ( ! self::is_working_time( $settings, ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() ) ) ) {
			return $done;
		}
		$table  = Schema::table_name( 'sales_leads' );
		$people = $this->sales->people();
		$stamp  = gmdate( 'Y-m-d H:i:s', $now );
		$ago    = static function ( $hours ) use ( $now ) {
			return gmdate( 'Y-m-d H:i:s', $now - (int) round( (float) $hours * HOUR_IN_SECONDS ) );
		};

		// First reminder, to whoever has the lead. A lead nobody owns goes to the address for uncovered leads.
		$due = array();
		foreach ( array( 'hot' => 'remind_hot_hours', 'warm' => 'remind_warm_hours' ) as $kind => $key ) {
			if ( (float) $settings[ $key ] > 0 ) {
				$due = array_merge( $due, $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'new' AND reasons NOT LIKE '%%needs_review%%' AND reasons NOT LIKE '%%past_record%%' AND kind = %s AND reminded_at IS NULL AND created_at <= %s ORDER BY created_at ASC LIMIT 200", $kind, $ago( $settings[ $key ] ) ), ARRAY_A ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		$batches = array();
		foreach ( $due as $row ) {
			$person = $people[ (int) $row['person_id'] ] ?? null;
			$to     = $person ? (string) $person['email'] : (string) $settings['unassigned_email'];
			$batches[ $to ]['name']   = $person['name'] ?? '';
			$batches[ $to ]['rows'][] = $row;
		}
		foreach ( $batches as $to => $batch ) {
			$count = count( $batch['rows'] );
			if ( '' !== $to && $this->router->send( $to, sprintf( _n( '%d lead is waiting for a reply', '%d leads are waiting for a reply', $count, 'adaptive-customer-engagement' ), $count ), ( $batch['name'] ? "Hello {$batch['name']},\n\n" : '' ) . "Nobody has marked these as contacted yet:\n\n" . implode( "\n\n", array_map( array( LeadRouter::class, 'describe' ), $batch['rows'] ) ) . "\n\nOpen them: " . admin_url( 'admin.php?page=adaptive-customer-engagement-leads' ) ) ) {
				++$done['emails'];
			}
			// Marked even with no address to send to, so the lead still shows as overdue and is not looked at again every hour.
			$ids = implode( ',', array_map( 'intval', wp_list_pluck( $batch['rows'], 'id' ) ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET reminded_at = %s WHERE id IN ({$ids})", $stamp ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$done['reminded'] += $count;
		}

		// Second step: still untouched some hours after the reminder, so tell the manager.
		if ( (float) $settings['escalate_hours'] > 0 ) {
			$late = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'new' AND reasons NOT LIKE '%%needs_review%%' AND reasons NOT LIKE '%%past_record%%' AND person_id IS NOT NULL AND reminded_at IS NOT NULL AND escalated_at IS NULL AND reminded_at <= %s ORDER BY created_at ASC LIMIT 200", $ago( $settings['escalate_hours'] ) ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $late ) {
				$lines = array_map(
					static function ( $row ) use ( $people ) {
						return ( $people[ (int) $row['person_id'] ]['name'] ?? 'Nobody' ) . ":\n" . LeadRouter::describe( $row );
					},
					$late
				);
				$count = count( $late );
				if ( $settings['unassigned_email'] && $this->router->send( (string) $settings['unassigned_email'], sprintf( _n( '%d lead has had no reply after a reminder', '%d leads have had no reply after a reminder', $count, 'adaptive-customer-engagement' ), $count ), "These were sent to a salesperson, who was reminded, and are still not marked as contacted:\n\n" . implode( "\n\n", $lines ) . "\n\nOpen them: " . admin_url( 'admin.php?page=adaptive-customer-engagement-leads' ) ) ) {
					++$done['emails'];
				}
				$ids = implode( ',', array_map( 'intval', wp_list_pluck( $late, 'id' ) ) );
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET escalated_at = %s WHERE id IN ({$ids})", $stamp ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$done['escalated'] = $count;
			}
		}
		return $done;
	}
}
