<?php
/**
 * How leads were handled: per salesperson and per area, for a date range.
 *
 * @package AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Report {
	public const HOOK = 'ace_sales_weekly_report';

	/** @var SalesRepository */
	private $sales;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?: new SalesRepository();
	}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'send_weekly' ) );
		add_action( 'init', array( $this, 'schedule' ), 32 );
	}

	/** Monday at 8am site time, while the weekly email is switched on. */
	public function schedule(): void {
		$wanted = ! empty( LeadRouter::defaults()['weekly_report'] );
		$next   = wp_next_scheduled( self::HOOK );
		if ( $wanted && ! $next ) {
			wp_schedule_event( ( new \DateTimeImmutable( 'next monday 08:00', wp_timezone() ) )->getTimestamp(), 'weekly', self::HOOK );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Figures for leads received in the range, with the same-length period before it for comparison.
	 *
	 * @param int      $days   Length of the range in days, ending now.
	 * @param int|null $person Limit to one salesperson.
	 * @param int|null $now    Unix time, for tests.
	 * @return array<string,mixed>
	 */
	public function build( int $days = 30, ?int $person = null, ?int $now = null ): array {
		$days   = max( 1, min( 366, $days ) );
		$now    = $now ?: time();
		$from   = $now - $days * DAY_IN_SECONDS;
		$people = $this->sales->people();
		$areas  = wp_list_pluck( $this->sales->territories(), 'name', 'id' );
		$named  = static function ( array $rows, array $names, string $nobody ) {
			foreach ( $rows as &$row ) {
				$row['name'] = $row['id'] ? ( $names[ $row['id'] ] ?? '#' . $row['id'] ) : $nobody;
			}
			return $rows;
		};
		$people_names = wp_list_pluck( $people, 'name', 'id' );
		return array(
			'days'     => $days,
			'from'     => gmdate( 'c', $from ),
			'to'       => gmdate( 'c', $now ),
			'total'    => $this->rows( '', $from, $now, $person )[0] ?? self::blank(),
			'previous' => $this->rows( '', $from - $days * DAY_IN_SECONDS, $from, $person )[0] ?? self::blank(),
			'people'   => $named( $this->rows( 'person_id', $from, $now, $person ), $people_names, __( 'Nobody', 'adaptive-customer-engagement' ) ),
			'areas'    => $named( $this->rows( 'territory_id', $from, $now, $person ), $areas, __( 'No area', 'adaptive-customer-engagement' ) ),
		);
	}

	/** @return array<string,mixed> */
	private static function blank(): array {
		return array( 'id' => 0, 'leads' => 0, 'hot' => 0, 'warm' => 0, 'waiting' => 0, 'overdue' => 0, 'replied' => 0, 'won' => 0, 'lost' => 0, 'won_value' => 0.0, 'reply_hours' => null );
	}

	/** @return array<int,array<string,mixed>> */
	private function rows( string $group, int $from, int $to, ?int $person ): array {
		global $wpdb;
		$table  = Schema::table_name( 'sales_leads' );
		$select = $group ? "COALESCE({$group}, 0)" : '0';
		$where  = null === $person ? '' : $wpdb->prepare( ' AND person_id = %d', $person );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select} AS id, COUNT(*) AS leads, SUM(kind = 'hot') AS hot, SUM(kind = 'warm') AS warm,
					SUM(status = 'new') AS waiting, SUM(status = 'new' AND reminded_at IS NOT NULL) AS overdue,
					SUM(contacted_at IS NOT NULL) AS replied, SUM(outcome = 'won') AS won, SUM(outcome = 'lost') AS lost,
					SUM(IF(outcome = 'won', order_total, 0)) AS won_value,
					AVG(IF(contacted_at IS NOT NULL, TIMESTAMPDIFF(MINUTE, created_at, contacted_at), NULL)) / 60 AS reply_hours
				FROM {$table} WHERE created_at >= %s AND created_at < %s{$where} GROUP BY 1 ORDER BY leads DESC",
				gmdate( 'Y-m-d H:i:s', $from ),
				gmdate( 'Y-m-d H:i:s', $to )
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable
		foreach ( $rows as &$row ) {
			foreach ( $row as $key => $value ) {
				$row[ $key ] = 'reply_hours' === $key ? ( null === $value ? null : round( (float) $value, 1 ) ) : ( 'won_value' === $key ? round( (float) $value, 2 ) : (int) $value );
			}
		}
		return $rows;
	}

	public function send_weekly(): bool {
		$settings = LeadRouter::defaults();
		$to       = (string) $settings['unassigned_email'];
		$report   = $this->build( 7 );
		if ( '' === $to || empty( $settings['weekly_report'] ) || ( ! $report['total']['leads'] && ! $report['previous']['leads'] ) ) {
			return false;
		}
		$line = static function ( array $row ): string {
			return sprintf(
				'%s: %d leads (%d hot), %d replied%s, %d won, %d lost, %d still waiting%s',
				$row['name'],
				$row['leads'],
				$row['hot'],
				$row['replied'],
				null === $row['reply_hours'] ? '' : sprintf( ' in %s hours on average', $row['reply_hours'] ),
				$row['won'],
				$row['lost'],
				$row['waiting'],
				$row['overdue'] ? sprintf( ' (%d overdue)', $row['overdue'] ) : ''
			);
		};
		$total = $report['total'];
		$body  = sprintf( "Leads in the last 7 days: %d (the 7 days before: %d).\nWon %d, lost %d, still waiting %d.\n\nBy salesperson\n", $total['leads'], $report['previous']['leads'], $total['won'], $total['lost'], $total['waiting'] )
			. implode( "\n", array_map( $line, $report['people'] ) ) . "\n\nBy area\n" . implode( "\n", array_map( $line, $report['areas'] ) )
			. "\n\nOpen the report: " . admin_url( 'admin.php?page=adaptive-customer-engagement-sales&tab=report' );
		return ( new LeadRouter( $this->sales ) )->send( $to, 'Weekly leads report', $body );
	}
}
