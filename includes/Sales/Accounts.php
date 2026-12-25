<?php
/**
 * Company accounts: one place for everything known about a company, with an owner and a next step.
 *
 * Joining two records only points one at the other. Nothing is copied or rewritten, so a join is undone by
 * removing the pointer, and a record that had others joined to it takes them with it when it is separated.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Enrichment\MatchEvidence;
use ACE\AdaptiveCustomerEngagement\Tracking\FormCaptureService;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Accounts {
	private const PAGE     = 25;
	private const PAIRS    = 50;
	private const NETWORKS = array( 'isp', 'hosting', 'proxy', 'broadband', 'mobile', 'vpn' );

	/** @var SalesRepository */
	private $sales;
	/** @var array<int,int>|null Joined record => the record it points at. */
	private $links;

	public function __construct( ?SalesRepository $sales = null ) {
		$this->sales = $sales ?: new SalesRepository();
	}

	private function links(): array {
		global $wpdb;
		if ( null === $this->links ) {
			$this->links = array();
			foreach ( $wpdb->get_results( 'SELECT company_id, main_id FROM ' . Schema::table_name( 'accounts' ) . ' WHERE main_id IS NOT NULL', ARRAY_A ) ?: array() as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$this->links[ (int) $row['company_id'] ] = (int) $row['main_id'];
			}
		}
		return $this->links;
	}

	/** The account a company record belongs to: itself, unless it has been joined to another. */
	public function main( int $id ): int {
		for ( $step = 0; $step < 50 && isset( $this->links()[ $id ] ); ++$step ) {
			$id = $this->links()[ $id ];
		}
		return $id;
	}

	/** Every company record in an account, the main one first. */
	public function members( int $id ): array {
		$all = array( $this->main( $id ) );
		for ( $i = 0; $i < count( $all ); ++$i ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall
			$all = array_values( array_unique( array_merge( $all, array_keys( $this->links(), $all[ $i ], true ) ) ) );
		}
		return $all;
	}

	/** @return array<int,array<string,mixed>> Company rows by ID. */
	private function companies( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $ids ? array_column( $wpdb->get_results( 'SELECT id, name, domain, type, source_provider, last_seen FROM ' . Schema::table_name( 'companies' ) . ' WHERE id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) ?: array(), null, 'id' ) : array();
	}

	/** @return array<int,array<string,mixed>> Account rows by company ID. */
	private function rows( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $ids ? array_column( $wpdb->get_results( 'SELECT * FROM ' . Schema::table_name( 'accounts' ) . ' WHERE company_id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) ?: array(), null, 'company_id' ) : array();
	}

	/** Changes one account row, making it when there is none. */
	private function write( int $id, array $change ): void {
		global $wpdb;
		$table  = Schema::table_name( 'accounts' );
		$change = $change + array( 'updated_at' => current_time( 'mysql', true ) );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT company_id FROM {$table} WHERE company_id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->update( $table, $change, array( 'company_id' => $id ) );
		} else {
			$wpdb->insert( $table, $change + array( 'company_id' => $id ) );
		}
	}

	/**
	 * Owner and next step of an account. A joined record's own are used until the main record is given its own.
	 *
	 * @return array{owner_id:int,next_step:string,next_on:?string}
	 */
	private function standing( array $members, array $rows ): array {
		$out = array( 'owner_id' => 0, 'next_step' => '', 'next_on' => null );
		foreach ( $members as $id ) {
			if ( isset( $rows[ $id ]['owner_id'] ) ) {
				$out['owner_id'] = (int) $rows[ $id ]['owner_id']; // 0 is "nobody", chosen on purpose.
				break;
			}
		}
		foreach ( $members as $id ) {
			if ( isset( $rows[ $id ]['next_step'] ) ) {
				$out['next_step'] = (string) $rows[ $id ]['next_step'];
				$out['next_on']   = $rows[ $id ]['next_on'] ?: null;
				break;
			}
		}
		return $out;
	}

	/** The salesperson who should have a new lead from this company, or null. Someone away is stood in for by their cover. */
	public function route( int $company_id, array $route ): ?array {
		if ( ! $company_id ) {
			return null;
		}
		$members = $this->members( $company_id );
		$people  = $this->sales->people();
		$owner   = $people[ $this->standing( $members, $this->rows( $members ) )['owner_id'] ] ?? null;
		if ( ! $owner ) {
			return null;
		}
		$today = current_time( 'Y-m-d' );
		if ( TerritoryResolver::is_available( $owner, $today ) ) {
			return array( 'person' => $owner, 'reason' => 'account' ) + $route;
		}
		$cover = $people[ (int) ( $owner['settings']['cover_id'] ?? 0 ) ] ?? null;
		return 'away' === ( $owner['status'] ?? '' ) && $cover && TerritoryResolver::is_available( $cover, $today ) ? array( 'person' => $cover, 'reason' => 'cover', 'covering_for' => $owner ) + $route : null;
	}

	/** The company record a lead belongs to, from its email address or company name. 0 when there is none. */
	public function company_for( string $email, string $name ): int {
		global $wpdb;
		$table  = Schema::table_name( 'companies' );
		$domain = strtolower( (string) substr( strrchr( $email, '@' ) ?: '', 1 ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== $domain && ! in_array( $domain, FormCaptureService::GENERIC_EMAIL_DOMAINS, true ) ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE domain = %s AND ignored = 0 ORDER BY id DESC LIMIT 1", $domain ) );
			if ( $id ) {
				return $id;
			}
		}
		return '' !== trim( $name ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE name = %s AND ignored = 0 AND COALESCE(type, '') NOT IN ('" . implode( "','", self::NETWORKS ) . "') ORDER BY id DESC LIMIT 1", trim( $name ) ) ) : 0;
		// phpcs:enable
	}

	/**
	 * Every company with a lead, a form, a chat that gave details, a call, or an owner or next step.
	 * Companies that only visited stay on the Companies screen.
	 *
	 * @return array<int,array<string,mixed>> Keyed by the account's main record.
	 */
	private function all(): array {
		global $wpdb;
		$t = static function ( string $name ): string { return Schema::table_name( $name ); };
		// phpcs:disable WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results(
			"SELECT c.id, c.name, c.domain, c.type, SUM(x.leads) AS leads, SUM(x.open_leads) AS open_leads, MAX(x.last_at) AS last_at
			FROM (
				SELECT company_id, COUNT(*) AS leads, SUM(status <> 'closed') AS open_leads, MAX(created_at) AS last_at FROM {$t( 'sales_leads' )} WHERE company_id IS NOT NULL GROUP BY company_id
				UNION ALL SELECT company_id, 0, 0, MAX(created_at) FROM {$t( 'form_submissions' )} WHERE company_id IS NOT NULL GROUP BY company_id
				UNION ALL SELECT company_id, 0, 0, MAX(last_message_at) FROM {$t( 'chat_conversations' )} WHERE company_id IS NOT NULL AND (contact_email <> '' OR contact_company <> '') GROUP BY company_id
				UNION ALL SELECT matched_company_id, 0, 0, MAX(started_at) FROM {$t( 'calls' )} WHERE matched_company_id IS NOT NULL GROUP BY matched_company_id
				UNION ALL SELECT company_id, 0, 0, NULL FROM {$t( 'accounts' )}
			) x JOIN {$t( 'companies' )} c ON c.id = x.company_id
			WHERE c.ignored = 0 AND COALESCE(c.type, '') NOT IN ('" . implode( "','", self::NETWORKS ) . "')
			GROUP BY c.id",
			ARRAY_A
		) ?: array();
		// phpcs:enable
		$held = array_column( $wpdb->get_results( 'SELECT * FROM ' . $t( 'accounts' ), ARRAY_A ) ?: array(), null, 'company_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( $rows as $row ) {
			$main = $this->main( (int) $row['id'] );
			if ( ! isset( $out[ $main ] ) ) {
				$out[ $main ] = array( 'id' => $main, 'name' => $row['name'], 'domain' => (string) $row['domain'], 'type' => (string) $row['type'], 'leads' => 0, 'open_leads' => 0, 'last_at' => null, 'also' => array() );
			}
			$one = &$out[ $main ];
			if ( (int) $row['id'] === $main ) {
				$one = array_merge( $one, array( 'name' => $row['name'], 'domain' => (string) $row['domain'], 'type' => (string) $row['type'] ) );
			} else {
				$one['also'][] = $row['name'];
			}
			$one['leads']      += (int) $row['leads'];
			$one['open_leads'] += (int) $row['open_leads'];
			$one['last_at']     = max( $one['last_at'], $row['last_at'] );
			unset( $one );
		}
		foreach ( $out as $id => $one ) {
			$out[ $id ] += $this->standing( $this->members( $id ), $held );
		}
		return $out;
	}

	/**
	 * @param array{search?:string,owner?:string,show?:string,page?:int} $filters owner is an ID, or "0" for nobody. show is due or open.
	 */
	public function listing( array $filters ): array {
		$all    = $this->all();
		$today  = current_time( 'Y-m-d' );
		$search = strtolower( trim( (string) ( $filters['search'] ?? '' ) ) );
		$owner  = (string) ( $filters['owner'] ?? '' );
		$show   = (string) ( $filters['show'] ?? '' );
		$items  = array_filter(
			$all,
			static function ( array $one ) use ( $search, $owner, $show, $today ): bool {
				return ( '' === $search || false !== strpos( strtolower( implode( ' ', array_merge( array( $one['name'], $one['domain'] ), $one['also'] ) ) ), $search ) )
					&& ( '' === $owner || (int) $owner === $one['owner_id'] )
					&& ( 'due' !== $show || ( $one['next_on'] && $one['next_on'] <= $today ) )
					&& ( 'open' !== $show || $one['open_leads'] > 0 );
			}
		);
		// What is due comes first, oldest first; then the most recent contact.
		$due = static function ( array $one ) use ( $today ): string { return $one['next_on'] && $one['next_on'] <= $today ? $one['next_on'] : '9999'; };
		usort( $items, static function ( array $a, array $b ) use ( $due ): int { return strcmp( $due( $a ), $due( $b ) ) ?: ( strcmp( (string) $b['last_at'], (string) $a['last_at'] ) ?: $a['id'] <=> $b['id'] ); } );
		$page = max( 1, (int) ( $filters['page'] ?? 1 ) );
		return array(
			'items'   => array_map( static function ( array $one ) use ( $today ): array { return $one + array( 'due' => $one['next_on'] && $one['next_on'] <= $today ); }, array_slice( $items, ( $page - 1 ) * self::PAGE, self::PAGE ) ),
			'total'   => count( $items ),
			'page'    => $page,
			'pages'   => max( 1, (int) ceil( count( $items ) / self::PAGE ) ),
			'pairs'   => $this->pairs( $all ),
			'people'  => $this->people(),
		);
	}

	private function people(): array {
		return array_values( array_map( static function ( array $one ): array { return array( 'id' => (int) $one['id'], 'name' => (string) $one['name'] ); }, $this->sales->people() ) );
	}

	/** Accounts that look like the same company and have not been looked at yet. */
	private function pairs( array $all ): array {
		global $wpdb;
		$apart = array();
		foreach ( $wpdb->get_results( 'SELECT low_id, high_id FROM ' . Schema::table_name( 'account_pairs' ), ARRAY_A ) ?: array() as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$apart[ $row['low_id'] . '-' . $row['high_id'] ] = true;
		}
		$bins = array();
		foreach ( $all as $id => $one ) {
			$domain = preg_replace( '/^www\./', '', strtolower( trim( $one['domain'] ) ) );
			if ( '' !== $domain && ! in_array( $domain, FormCaptureService::GENERIC_EMAIL_DOMAINS, true ) ) {
				$bins[ 'd:' . $domain ][] = $id;
			}
			$name = MatchEvidence::plain_name( $one['name'] );
			if ( '' !== $name ) {
				$bins[ 'n:' . $name ][] = $id;
			}
		}
		$out = array();
		foreach ( $bins as $key => $ids ) {
			// The account with the most on it is offered as the one to keep.
			usort( $ids, static function ( int $a, int $b ) use ( $all ): int { return ( $all[ $b ]['leads'] <=> $all[ $a ]['leads'] ) ?: ( $a <=> $b ); } );
			foreach ( array_slice( $ids, 1 ) as $id ) {
				$pair = min( $ids[0], $id ) . '-' . max( $ids[0], $id );
				if ( isset( $apart[ $pair ] ) ) {
					continue;
				}
				$out[ $pair ]          = $out[ $pair ] ?? array( 'keep' => array( 'id' => $ids[0], 'name' => $all[ $ids[0] ]['name'], 'domain' => $all[ $ids[0] ]['domain'] ), 'join' => array( 'id' => $id, 'name' => $all[ $id ]['name'], 'domain' => $all[ $id ]['domain'] ), 'why' => array() );
				$out[ $pair ]['why'][] = 'd' === $key[0] ? 'domain' : 'name';
				if ( count( $out ) >= self::PAIRS ) {
					break 2;
				}
			}
		}
		return array_values( $out );
	}

	private function missing(): WP_Error {
		return new WP_Error( 'ace_account_missing', __( 'That company could not be found.', 'adaptive-customer-engagement' ), array( 'status' => 404 ) );
	}

	/** Join one account to another. Undone by separate(). */
	public function join( int $id, int $keep ) {
		$id   = $this->main( $id );
		$keep = $this->main( $keep );
		if ( 2 !== count( $this->companies( array( $id, $keep ) ) ) ) {
			return $id === $keep ? new WP_Error( 'ace_account_same', __( 'These are already one account.', 'adaptive-customer-engagement' ), array( 'status' => 409 ) ) : $this->missing();
		}
		$this->write( $id, array( 'main_id' => $keep, 'joined_by' => get_current_user_id(), 'joined_at' => current_time( 'mysql', true ) ) );
		$this->links = null;
		return $keep;
	}

	/** Undo a join, and do not suggest it again. */
	public function separate( int $id ) {
		$from = $this->links()[ $id ] ?? 0;
		if ( ! $from ) {
			return $this->missing();
		}
		$keep = $this->main( $id );
		$this->write( $id, array( 'main_id' => null, 'joined_by' => null, 'joined_at' => null ) );
		$this->links = null;
		$this->keep_apart( $id, $keep );
		return $keep;
	}

	public function keep_apart( int $one, int $two ): void {
		global $wpdb;
		if ( $one && $two && $one !== $two ) {
			$wpdb->replace( Schema::table_name( 'account_pairs' ), array( 'low_id' => min( $one, $two ), 'high_id' => max( $one, $two ), 'decided_by' => get_current_user_id(), 'decided_at' => current_time( 'mysql', true ) ) );
		}
	}

	/**
	 * Set the owner or next step.
	 *
	 * @param array{owner_id?:mixed,next_step?:mixed,next_on?:mixed} $data Only what is sent is changed.
	 */
	public function save( int $id, array $data ) {
		global $wpdb;
		$id = $this->main( $id );
		if ( ! $this->companies( array( $id ) ) ) {
			return $this->missing();
		}
		$change = array();
		if ( array_key_exists( 'owner_id', $data ) ) {
			$owner = absint( $data['owner_id'] );
			if ( $owner && ! isset( $this->sales->people()[ $owner ] ) ) {
				return new WP_Error( 'ace_account_owner', __( 'That salesperson no longer exists.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
			}
			$change['owner_id'] = $owner;
			if ( $owner ) {
				// Leads somebody already has stay with them.
				$leads = Schema::table_name( 'sales_leads' );
				$ids   = $wpdb->get_col( "SELECT id FROM {$leads} WHERE person_id IS NULL AND status <> 'closed' AND company_id IN (" . implode( ',', $this->members( $id ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $ids as $lead ) {
					$wpdb->update( $leads, array( 'person_id' => $owner, 'route_reason' => 'account', 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $lead ) );
					LeadRouter::updated( (int) $lead );
				}
			}
		}
		if ( array_key_exists( 'next_step', $data ) || array_key_exists( 'next_on', $data ) ) {
			$on                  = (string) ( $data['next_on'] ?? '' );
			$change['next_step'] = mb_substr( sanitize_text_field( (string) ( $data['next_step'] ?? '' ) ), 0, 255 );
			$change['next_on']   = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $on, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $on : null;
		}
		if ( $change ) {
			$this->write( $id, $change );
		}
		return $id;
	}

	/** Open an account for a lead that has none, or by name. */
	public function open( int $lead_id, string $name = '' ) {
		global $wpdb;
		$leads = Schema::table_name( 'sales_leads' );
		$lead  = $lead_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$leads} WHERE id = %d", $lead_id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $lead && $lead['company_id'] ) {
			return $this->main( (int) $lead['company_id'] );
		}
		$name = mb_substr( sanitize_text_field( $lead ? (string) $lead['contact_company'] : $name ), 0, 190 );
		if ( '' === $name ) {
			return new WP_Error( 'ace_account_name', __( 'A company name is needed first.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		$email = $lead ? (string) $lead['contact_email'] : '';
		$id    = $this->company_for( $email, $name );
		if ( ! $id ) {
			$now    = current_time( 'mysql', true );
			$domain = strtolower( (string) substr( strrchr( $email, '@' ) ?: '', 1 ) );
			$wpdb->insert( Schema::table_name( 'companies' ), array( 'name' => $name, 'domain' => in_array( $domain, FormCaptureService::GENERIC_EMAIL_DOMAINS, true ) ? '' : $domain, 'source_provider' => 'account', 'confidence' => 'confirmed', 'first_seen' => $now, 'last_seen' => $now, 'created_at' => $now, 'updated_at' => $now ) );
			$id = (int) $wpdb->insert_id;
		}
		if ( ! $id ) {
			return $this->missing();
		}
		$this->write( $id, array() );
		if ( $lead ) {
			$wpdb->update( $leads, array( 'company_id' => $id ), array( 'id' => $lead_id ) );
		}
		return $this->main( $id );
	}

	/** One account with its people and its history. */
	public function detail( int $id ) {
		global $wpdb;
		$members   = $this->members( $id );
		$companies = $this->companies( $members );
		$main      = $companies[ $members[0] ] ?? null;
		if ( ! $main ) {
			return $this->missing();
		}
		$rows     = $this->rows( $members );
		$in       = implode( ',', $members );
		$contacts = array();
		$sources  = array(
			array( 'sales_leads', 'created_at' ),
			array( 'form_submissions', 'created_at' ),
			array( 'chat_conversations', 'last_message_at' ),
		);
		foreach ( $sources as $source ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $wpdb->get_results( 'SELECT contact_name AS name, contact_email AS email, contact_phone AS phone, ' . $source[1] . ' AS seen FROM ' . Schema::table_name( $source[0] ) . " WHERE company_id IN ({$in}) AND (contact_email <> '' OR contact_phone <> '') ORDER BY id DESC LIMIT 100", ARRAY_A ) ?: array() as $row ) {
				$key = strtolower( $row['email'] ?: preg_replace( '/\D/', '', (string) $row['phone'] ) );
				$old = $contacts[ $key ] ?? array( 'name' => '', 'email' => '', 'phone' => '', 'seen' => '' );
				$contacts[ $key ] = array( 'name' => $old['name'] ?: (string) $row['name'], 'email' => $old['email'] ?: (string) $row['email'], 'phone' => $old['phone'] ?: (string) $row['phone'], 'seen' => max( $old['seen'], (string) $row['seen'] ) );
			}
		}
		usort( $contacts, static function ( $a, $b ) { return strcmp( $b['seen'], $a['seen'] ); } );
		$joined = array();
		foreach ( array_slice( $members, 1 ) as $one ) {
			$by       = get_userdata( (int) ( $rows[ $one ]['joined_by'] ?? 0 ) );
			$joined[] = array( 'id' => $one, 'name' => (string) ( $companies[ $one ]['name'] ?? '' ), 'domain' => (string) ( $companies[ $one ]['domain'] ?? '' ), 'by' => $by ? $by->display_name : '', 'at' => (string) ( $rows[ $one ]['joined_at'] ?? '' ) );
		}
		return array(
			'id'       => (int) $main['id'],
			'name'     => (string) $main['name'],
			'domain'   => (string) $main['domain'],
			'type'     => (string) $main['type'],
			'joined'   => $joined,
			'contacts' => array_slice( $contacts, 0, 30 ),
			'history'  => ( new Timeline() )->for_companies( $members, array_filter( array_column( $contacts, 'email' ) ) ),
			'people'   => $this->people(),
			'profile'  => BusinessData::for_companies( $members ),
		) + $this->standing( $members, $rows );
	}

	/** Accounts a salesperson owns, for their own screen. */
	public function owned_by( int $person_id ): array {
		return array_values( array_filter( $this->all(), static function ( array $one ) use ( $person_id ): bool { return $person_id > 0 && $one['owner_id'] === $person_id; } ) );
	}
}
