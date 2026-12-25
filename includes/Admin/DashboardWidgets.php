<?php
/**
 * Widgets for the main WordPress dashboard: leads needing a reply, organisations that visited,
 * and which products or pages are gaining or losing interest.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Admin;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\BusinessData;
use ACE\AdaptiveCustomerEngagement\Sales\LeadRouter;
use ACE\AdaptiveCustomerEngagement\Sales\Prospects;
use ACE\AdaptiveCustomerEngagement\Sales\SalesRepository;
use ACE\AdaptiveCustomerEngagement\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class DashboardWidgets {
	private const ROWS          = 6;
	private const CACHE_SECONDS = 10 * MINUTE_IN_SECONDS;
	/** Matches sure enough to name on the dashboard. Providers word it either way. */
	private const SURE          = array( 'confirmed', 'likely', 'high', 'medium' );
	private const NETWORKS      = array( 'isp', 'hosting', 'proxy', 'broadband', 'mobile' );

	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'add' ) );
	}

	public function add(): void {
		// Leads carry contact details, so they need the same permission as the leads inbox.
		if ( current_user_can( Capabilities::MANAGE ) && ( LeadRouter::is_collecting( new SalesRepository() ) || $this->leads()['waiting'] ) ) {
			$this->widget( 'ace_leads_widget', esc_html__( 'Leads needing a reply', 'adaptive-customer-engagement' ), array( $this, 'render_leads' ) );
		}
		if ( current_user_can( Capabilities::MANAGE ) && Prospects::source() ) {
			$this->widget( 'ace_prospects_widget', esc_html__( 'Businesses to contact', 'adaptive-customer-engagement' ), array( $this, 'render_prospects' ) );
		}
		if ( current_user_can( Capabilities::VIEW ) || current_user_can( Capabilities::MANAGE ) ) {
			if ( current_user_can( Capabilities::MANAGE ) && has_filter( 'ace_company_profiles' ) ) {
				$this->widget( 'ace_business_widget', esc_html__( 'Who your customers are', 'adaptive-customer-engagement' ), array( $this, 'render_business' ) );
			}
			$this->widget( 'ace_companies_widget', esc_html__( 'Organisations visiting', 'adaptive-customer-engagement' ), array( $this, 'render_companies' ) );
			$this->widget( 'ace_interest_widget', esc_html__( 'Product and service interest', 'adaptive-customer-engagement' ), array( $this, 'render_interest' ) );
		}
	}

	/** Top of the third column, until someone moves it. */
	private function widget( string $id, string $title, callable $show ): void {
		wp_add_dashboard_widget( $id, $title, $show, null, null, 'column3', 'high' );
	}

	/**
	 * Leads still waiting: hot first, then the longest wait.
	 *
	 * @return array{waiting:int,hot:int,unassigned:int,overdue:int,rows:array<int,array<string,mixed>>}
	 */
	public function leads(): array {
		global $wpdb;
		$table = Schema::table_name( 'sales_leads' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sum  = $wpdb->get_row( "SELECT COUNT(*) AS waiting, SUM(kind = 'hot') AS hot, SUM(person_id IS NULL) AS unassigned, SUM(reminded_at IS NOT NULL) AS overdue FROM {$table} WHERE status = 'new'", ARRAY_A ) ?: array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, kind, source, person_id, contact_name, contact_company, postcode, summary, reminded_at, created_at FROM {$table} WHERE status = 'new' ORDER BY kind = 'hot' DESC, created_at ASC LIMIT %d", self::ROWS ), ARRAY_A ) ?: array();
		// phpcs:enable
		return array(
			'waiting'    => (int) ( $sum['waiting'] ?? 0 ),
			'hot'        => (int) ( $sum['hot'] ?? 0 ),
			'unassigned' => (int) ( $sum['unassigned'] ?? 0 ),
			'overdue'    => (int) ( $sum['overdue'] ?? 0 ),
			'rows'       => $rows,
		);
	}

	/**
	 * Organisations seen in the last seven days that are matched well enough to name.
	 *
	 * @param int|null $now Unix time, for tests.
	 * @return array<int,array<string,mixed>>
	 */
	public function companies( ?int $now = null ): array {
		global $wpdb;
		$now       = $now ?: time();
		$sessions  = Schema::table_name( 'sessions' );
		$events    = Schema::table_name( 'events' );
		$companies = Schema::table_name( 'companies' );
		$sure      = implode( ',', array_fill( 0, count( self::SURE ), '%s' ) );
		$networks  = implode( ',', array_fill( 0, count( self::NETWORKS ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.name, c.type, c.confidence, c.source_payload, COUNT(DISTINCT s.id) AS visits, MAX(s.last_seen) AS last_seen, COUNT(e.id) AS pages,
					SUBSTRING_INDEX(GROUP_CONCAT(e.page_title ORDER BY e.id DESC SEPARATOR '\\n'), '\\n', 1) AS latest
				FROM {$sessions} s
				JOIN {$companies} c ON c.id = s.company_id AND c.ignored = 0
				LEFT JOIN {$events} e ON e.session_id = s.id AND e.event_type = 'pageview'
				WHERE s.is_bot = 0 AND s.ignored = 0 AND s.last_seen > %s AND s.last_seen <= %s
					AND c.confidence IN ({$sure}) AND COALESCE(c.type, '') NOT IN ({$networks})
				GROUP BY c.id ORDER BY pages DESC, last_seen DESC LIMIT %d",
				array_merge( array( gmdate( 'Y-m-d H:i:s', $now - WEEK_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $now ) ), self::SURE, self::NETWORKS, array( self::ROWS ) )
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable
		foreach ( $rows as &$row ) {
			$payload        = json_decode( (string) $row['source_payload'], true );
			$row['credits'] = array_values( array_filter( (array) ( $payload['extra']['attributions'] ?? array() ), 'is_string' ) );
			unset( $row['source_payload'] );
		}
		return $rows;
	}

	/**
	 * Views of each product in the last 30 days against the 30 days before. A site with no
	 * product views falls back to its pages, which is where a service business describes itself.
	 *
	 * @param int|null $now Unix time, for tests.
	 * @return array<int,array{id:int,title:string,views:int,before:int,types:array<int,string>}>
	 */
	public function interest( ?int $now = null ): array {
		$now = $now ?: time();
		/** Change which post types count as a site's products and services. */
		$types = array_filter( array_map( 'sanitize_key', (array) apply_filters( 'ace_dashboard_interest_post_types', array( 'product' ) ) ) );
		return $this->interest_in( $types, $now ) ?: $this->interest_in( array( 'page' ), $now );
	}

	private function interest_in( array $types, int $now ): array {
		global $wpdb;
		if ( ! $types ) {
			return array();
		}
		$sessions  = Schema::table_name( 'sessions' );
		$events    = Schema::table_name( 'events' );
		$companies = Schema::table_name( 'companies' );
		$list      = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sure      = implode( ',', array_fill( 0, count( self::SURE ), '%s' ) );
		$middle    = gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS );
		$start     = gmdate( 'Y-m-d H:i:s', $now - 60 * DAY_IN_SECONDS );
		$end       = gmdate( 'Y-m-d H:i:s', $now );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.post_id AS id, MAX(e.page_title) AS title, SUM(e.occurred_at > %s) AS views, SUM(e.occurred_at <= %s) AS earlier,
					GROUP_CONCAT(DISTINCT IF(e.occurred_at > %s AND c.confidence IN ({$sure}), c.type, NULL)) AS types
				FROM {$events} e
				JOIN {$sessions} s ON s.id = e.session_id AND s.is_bot = 0 AND s.ignored = 0
				LEFT JOIN {$companies} c ON c.id = s.company_id AND c.ignored = 0
				WHERE e.event_type = 'pageview' AND e.occurred_at > %s AND e.occurred_at <= %s AND e.post_id > 0 AND e.post_id <> %d AND e.post_type IN ({$list})
				GROUP BY e.post_id ORDER BY views DESC, earlier DESC LIMIT %d",
				array_merge( array( $middle, $middle, $middle ), self::SURE, array( $start, $end, (int) get_option( 'page_on_front' ) ), $types, array( self::ROWS ) )
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable
		return array_map(
			static function ( $row ) {
				return array(
					'id'     => (int) $row['id'],
					'title'  => get_the_title( (int) $row['id'] ) ?: (string) $row['title'],
					'views'  => (int) $row['views'],
					'before' => (int) $row['earlier'],
					'types'  => array_values( array_diff( array_filter( explode( ',', (string) $row['types'] ) ), self::NETWORKS, array( 'unknown', 'other' ) ) ),
				);
			},
			$rows
		);
	}

	public function render_leads(): void {
		$leads = $this->leads();
		if ( ! $leads['waiting'] ) {
			echo '<p>' . esc_html__( 'No leads are waiting. New enquiries and large orders appear here.', 'adaptive-customer-engagement' ) . '</p>';
			$this->link( 'leads', __( 'Open leads', 'adaptive-customer-engagement' ) );
			return;
		}
		echo '<p><strong>' . esc_html( sprintf( /* translators: %s: number of leads */ _n( '%s lead waiting', '%s leads waiting', $leads['waiting'], 'adaptive-customer-engagement' ), number_format_i18n( $leads['waiting'] ) ) ) . '</strong> · '
			. esc_html( sprintf( /* translators: 1: hot leads, 2: leads nobody owns, 3: overdue leads */ __( '%1$s hot, %2$s with nobody assigned, %3$s overdue', 'adaptive-customer-engagement' ), number_format_i18n( $leads['hot'] ), number_format_i18n( $leads['unassigned'] ), number_format_i18n( $leads['overdue'] ) ) ) . '</p>';
		$this->table(
			array( __( 'Lead', 'adaptive-customer-engagement' ), __( 'Waiting', 'adaptive-customer-engagement' ) ),
			array_map(
				static function ( $row ) {
					$state = array( 'hot' === $row['kind'] ? __( 'Hot', 'adaptive-customer-engagement' ) : __( 'Warm', 'adaptive-customer-engagement' ) );
					if ( null === $row['person_id'] ) {
						$state[] = __( 'nobody assigned', 'adaptive-customer-engagement' );
					}
					if ( $row['reminded_at'] ) {
						$state[] = __( 'overdue', 'adaptive-customer-engagement' );
					}
					return array( $row['contact_company'] ?: $row['contact_name'] ?: __( 'Name not given', 'adaptive-customer-engagement' ), implode( ' · ', $state ), human_time_diff( (int) strtotime( $row['created_at'] . ' UTC' ) ) );
				},
				$leads['rows']
			)
		);
		$this->link( 'leads', __( 'Open leads', 'adaptive-customer-engagement' ) );
	}

	public function render_prospects(): void {
		$list  = ( new Prospects() )->page( 0, false );
		$empty = array(
			'not_set_up' => __( 'Choose what makes a business worth contacting, and suggestions appear here.', 'adaptive-customer-engagement' ),
			'no_area'    => __( 'Add a sales territory, or choose the postcodes to look in, and suggestions appear here.', 'adaptive-customer-engagement' ),
			'pending'    => __( 'Suggestions are being looked up. Reload this page in a minute or two.', 'adaptive-customer-engagement' ),
			'error'      => $list['message'],
			'ok'         => __( 'Nothing matches at the moment. Suggestions are looked up again through the day.', 'adaptive-customer-engagement' ),
		);
		if ( ! $list['items'] ) {
			echo '<p>' . esc_html( $empty[ $list['state'] ] ?? '' ) . '</p>';
		} else {
			$this->table(
				array( __( 'Suggested', 'adaptive-customer-engagement' ), __( 'Postcode', 'adaptive-customer-engagement' ) ),
				array_map(
					static function ( $item ) {
						return array( (string) $item['name'], implode( ' · ', array_filter( array( $item['type'] ?? '', $item['reasons'][0] ?? '' ) ) ), (string) $item['postcode'] );
					},
					array_slice( $list['items'], 0, self::ROWS )
				)
			);
			if ( $list['credits'] ) {
				echo '<p class="description">' . esc_html( implode( ' ', $list['credits'] ) ) . '</p>';
			}
		}
		$this->link( 'prospects', 'not_set_up' === $list['state'] ? __( 'Choose what to look for', 'adaptive-customer-engagement' ) : __( 'Open prospects', 'adaptive-customer-engagement' ) );
	}

	public function render_business(): void {
		$data = ( new BusinessData() )->summary();
		if ( ! $data['with_details'] ) {
			echo '<p>' . esc_html__( 'Company details are looked up once a day. None have come back yet.', 'adaptive-customer-engagement' ) . '</p>';
		} else {
			/* translators: 1: companies with details, 2: all companies */
			echo '<p>' . esc_html( sprintf( __( 'Details found for %1$s of %2$s companies that have been in touch or ordered.', 'adaptive-customer-engagement' ), number_format_i18n( $data['with_details'] ), number_format_i18n( $data['companies'] ) ) ) . '</p>';
			$this->table(
				array( __( 'Most common industries', 'adaptive-customer-engagement' ), __( 'Companies', 'adaptive-customer-engagement' ) ),
				array_map( static function ( $one ) { return array( $one['name'], '', number_format_i18n( $one['count'] ) ); }, array_slice( $data['industries'], 0, self::ROWS ) )
			);
			if ( $data['credits'] ) {
				echo '<p class="description">' . esc_html( implode( ' ', $data['credits'] ) ) . '</p>';
			}
		}
		$this->link( 'business-data', __( 'Open business data', 'adaptive-customer-engagement' ) );
	}

	public function render_companies(): void {
		$rows = $this->cached( 'companies' );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No recognised organisations in the last 7 days. Most visits come from home or mobile connections, which cannot be named.', 'adaptive-customer-engagement' ) . '</p>';
		} else {
			$this->table(
				array( __( 'Last 7 days', 'adaptive-customer-engagement' ), __( 'Pages', 'adaptive-customer-engagement' ) ),
				array_map(
					static function ( $row ) {
						$sure = in_array( $row['confidence'], array( 'confirmed' ), true ) ? __( 'Confirmed', 'adaptive-customer-engagement' ) : __( 'Likely match', 'adaptive-customer-engagement' );
						return array( $row['name'], $sure . ( $row['latest'] ? ' · ' . $row['latest'] : '' ), number_format_i18n( (int) $row['pages'] ) );
					},
					$rows
				)
			);
			$credits = array_unique( array_merge( ...array_column( $rows, 'credits' ) ) );
			if ( $credits ) {
				echo '<p class="description">' . esc_html( implode( ' ', $credits ) ) . '</p>';
			}
		}
		$this->link( 'companies', __( 'Open companies', 'adaptive-customer-engagement' ) );
	}

	public function render_interest(): void {
		$rows = $this->cached( 'interest' );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No product or page views recorded in the last 60 days.', 'adaptive-customer-engagement' ) . '</p>';
		} else {
			$this->table(
				array( __( 'Last 30 days', 'adaptive-customer-engagement' ), __( 'Views', 'adaptive-customer-engagement' ) ),
				array_map(
					static function ( $row ) {
						$note = sprintf( /* translators: %s: number of views */ __( '%s in the 30 days before', 'adaptive-customer-engagement' ), number_format_i18n( $row['before'] ) );
						if ( $row['types'] ) {
							$note .= ' · ' . sprintf( /* translators: %s: kinds of organisation */ __( 'seen by: %s', 'adaptive-customer-engagement' ), implode( ', ', $row['types'] ) );
						}
						$arrow = $row['views'] > $row['before'] ? '▲ ' : ( $row['views'] < $row['before'] ? '▼ ' : '' );
						return array( $row['title'], $note, $arrow . number_format_i18n( $row['views'] ) );
					},
					$rows
				)
			);
		}
		$this->link( 'insight', __( 'Open product insight', 'adaptive-customer-engagement' ) );
	}

	/** The visit queries read a lot of rows, so the dashboard keeps their answers for a few minutes. */
	private function cached( string $what ): array {
		$rows = get_transient( 'ace_widget_' . $what );
		if ( ! is_array( $rows ) ) {
			$rows = $this->$what();
			set_transient( 'ace_widget_' . $what, $rows, self::CACHE_SECONDS );
		}
		return $rows;
	}

	/**
	 * @param array{0:string,1:string}                    $heads Column headings.
	 * @param array<int,array{0:string,1:string,2:string}> $rows  Title, note, figure.
	 */
	private function table( array $heads, array $rows ): void {
		echo '<table class="widefat striped" style="border:0"><thead><tr><th scope="col">' . esc_html( $heads[0] ) . '</th><th scope="col" style="text-align:right">' . esc_html( $heads[1] ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td style="overflow-wrap:anywhere"><strong>' . esc_html( wp_html_excerpt( wp_specialchars_decode( $row[0], ENT_QUOTES ), 90, '…' ) ) . '</strong><br><span class="description">' . esc_html( wp_html_excerpt( wp_specialchars_decode( $row[1], ENT_QUOTES ), 130, '…' ) ) . '</span></td><td style="text-align:right;white-space:nowrap">' . esc_html( $row[2] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private function link( string $page, string $label, array $args = array() ): void {
		$slug = '' === $page ? Menu::TOP_LEVEL_SLUG : Menu::PAGE_SLUG_PREFIX . $page;
		echo '<p><a href="' . esc_url( add_query_arg( array( 'page' => $slug ) + $args, admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a></p>';
	}
}
