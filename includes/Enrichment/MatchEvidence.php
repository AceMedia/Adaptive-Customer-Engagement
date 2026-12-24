<?php
/**
 * What links a visit to a company, whether that link proved right or wrong, and how each source of
 * matches is doing. A verdict comes from staff, or from the visitor saying who they are later on.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Enrichment;

use ACE\AdaptiveCustomerEngagement\Database\Repositories\CompanyRepository;
use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Sales\LeadClassifier;

defined( 'ABSPATH' ) || exit;

final class MatchEvidence {
	/** A match made because the same connection had declared the company before. */
	public const MEMORY = 'memory';

	/** Why staff say a match is wrong. */
	public const NOTES = array( 'different_company', 'closed', 'moved', 'is_isp', 'is_personal' );

	private const LEVELS   = array( 'unknown', 'weak', 'likely', 'confirmed' );
	private const NETWORKS = array( 'isp', 'hosting', 'proxy', 'broadband', 'mobile', 'vpn' );

	public function register(): void {
		add_action( 'ace_session_company_declared', array( $this, 'on_declared' ), 10, 4 );
	}

	/** Company names compared without case, punctuation or legal endings. */
	public static function same_company( array $one, array $two ): bool {
		if ( ! empty( $one['id'] ) && (int) $one['id'] === (int) ( $two['id'] ?? 0 ) ) {
			return true;
		}
		$domain = static function ( array $row ): string {
			return preg_replace( '/^www\./', '', strtolower( trim( (string) ( $row['domain'] ?? '' ) ) ) );
		};
		if ( '' !== $domain( $one ) && $domain( $one ) === $domain( $two ) ) {
			return true;
		}
		$name = self::plain_name( (string) ( $one['name'] ?? '' ) );
		return '' !== $name && $name === self::plain_name( (string) ( $two['name'] ?? '' ) );
	}

	/** A company name without case, punctuation or legal ending, for comparing. */
	public static function plain_name( string $name ): string {
		$text = strtolower( remove_accents( html_entity_decode( $name, ENT_QUOTES ) ) );
		$text = trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', str_replace( array( '&', "'", '.' ), array( ' and ', '', '' ), $text ) ) );
		return (string) preg_replace( array( '/^the /', '/( (ltd|limited|plc|llp|llc|inc|gmbh|cic))+$/' ), '', $text );
	}

	/**
	 * What a visit's company match rests on.
	 *
	 * @param array<string,mixed> $session id, ip_hash, company_confidence.
	 * @param array<string,mixed> $company id, name, domain, type, source_provider.
	 * @return array{provider:string,certainty:string,expires_at:string,extra:array<string,mixed>,conflict:string,declared_at:string}
	 */
	public function basis( array $session, array $company ): array {
		global $wpdb;
		$hash  = (string) ( $session['ip_hash'] ?? '' );
		$basis = array(
			'provider'    => (string) ( $company['source_provider'] ?? '' ),
			'certainty'   => self::LEVELS[ LeadClassifier::certainty_level( (string) ( $session['company_confidence'] ?? '' ) ) ],
			'expires_at'  => '',
			'extra'       => array(),
			'conflict'    => '',
			'declared_at' => '',
		);
		if ( '' === $hash ) {
			return $basis;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$memory  = $wpdb->get_row( $wpdb->prepare( 'SELECT company_id AS id, company_name AS name, company_domain AS domain, last_seen FROM ' . Schema::table_name( 'ip_company_memory' ) . ' WHERE ip_hash = %s', $hash ), ARRAY_A );
		$answers = $wpdb->get_results( $wpdb->prepare( 'SELECT provider, response, company_name AS name, company_domain AS domain, expires_at FROM ' . Schema::table_name( 'enrichment_cache' ) . ' WHERE ip_hash = %s ORDER BY created_at DESC LIMIT 5', $hash ), ARRAY_A ) ?: array();
		// phpcs:enable
		foreach ( $answers as $answer ) {
			if ( self::same_company( $answer, array( 'name' => $company['name'] ?? '', 'domain' => $company['domain'] ?? '' ) ) ) {
				$data                = json_decode( (string) $answer['response'], true );
				$basis['provider']   = (string) $answer['provider'];
				$basis['expires_at'] = (string) $answer['expires_at'];
				$basis['extra']      = is_array( $data['extra'] ?? null ) ? $data['extra'] : array();
				break;
			}
		}
		if ( $memory ) {
			if ( self::same_company( $memory, $company ) ) {
				$basis['declared_at'] = (string) $memory['last_seen'];
				if ( ! $basis['expires_at'] ) {
					$basis['provider'] = self::MEMORY;
				}
			} else {
				$basis['conflict'] = (string) $memory['name'];
			}
		}
		return $basis;
	}

	/**
	 * Evidence for a list of leads that came from visits, keyed by lead ID.
	 *
	 * @param array<int,array<string,mixed>> $leads Lead rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function for_leads( array $leads ): array {
		global $wpdb;
		$leads = array_filter(
			$leads,
			static function ( $lead ) {
				return 'visit' === $lead['source'];
			}
		);
		if ( ! $leads ) {
			return array();
		}
		$ids = static function ( string $key ) use ( $leads ): string {
			return implode( ',', array_unique( array_map( 'absint', wp_list_pluck( $leads, $key ) ) ) ) ?: '0';
		};
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		$companies = array_column( $wpdb->get_results( 'SELECT id, name, domain, type, confidence, source_provider, source_payload FROM ' . Schema::table_name( 'companies' ) . " WHERE id IN ({$ids( 'company_id' )})", ARRAY_A ) ?: array(), null, 'id' );
		$sessions  = array_column( $wpdb->get_results( 'SELECT id, ip_hash, company_id, company_confidence FROM ' . Schema::table_name( 'sessions' ) . " WHERE id IN ({$ids( 'session_id' )})", ARRAY_A ) ?: array(), null, 'id' );
		$verdicts  = array_column( $wpdb->get_results( 'SELECT lead_id, verdict, note_code, provider, certainty FROM ' . Schema::table_name( 'match_verdicts' ) . " WHERE verdict_source = 'staff' AND lead_id IN ({$ids( 'id' )}) ORDER BY id", ARRAY_A ) ?: array(), null, 'lead_id' );
		// phpcs:enable
		$out = array();
		foreach ( $leads as $lead ) {
			$verdict = $verdicts[ $lead['id'] ] ?? null;
			$company = $companies[ (int) $lead['company_id'] ] ?? null;
			if ( ! $company ) {
				// A link marked wrong is gone, but the verdict is still worth showing.
				if ( $verdict ) {
					$out[ (int) $lead['id'] ] = array( 'certainty' => $verdict['certainty'], 'provider' => self::label( $verdict['provider'] ), 'expires_at' => '', 'expired' => false, 'declared_at' => '', 'conflict' => '', 'premises' => '', 'credits' => array(), 'verdict' => $verdict['verdict'] );
				}
				continue;
			}
			$session = $sessions[ (int) $lead['session_id'] ] ?? array();
			$basis   = $this->basis( $session, $company );
			$payload = json_decode( (string) $company['source_payload'], true );
			$place   = is_array( $basis['extra']['premises'] ?? null ) ? $basis['extra']['premises'] : array();
			if ( ! $session ) {
				$basis['certainty'] = self::LEVELS[ LeadClassifier::certainty_level( (string) $company['confidence'] ) ];
			}
			$out[ (int) $lead['id'] ] = array(
				'certainty'   => $basis['certainty'],
				'provider'    => self::label( $basis['provider'] ),
				'expires_at'  => $basis['expires_at'],
				'expired'     => '' !== $basis['expires_at'] && strtotime( $basis['expires_at'] . ' UTC' ) < time(),
				'declared_at' => $basis['declared_at'],
				'conflict'    => $basis['conflict'],
				'premises'    => implode( ', ', array_filter( array_map( static function ( $key ) use ( $place ) { return is_scalar( $place[ $key ] ?? null ) ? sanitize_text_field( (string) $place[ $key ] ) : ''; }, array( 'line_1', 'town', 'postcode' ) ) ) ),
				'credits'     => array_values( array_filter( (array) ( $basis['extra']['attributions'] ?? $payload['extra']['attributions'] ?? array() ), 'is_string' ) ),
				'verdict'     => $verdict['verdict'] ?? '',
			);
		}
		return $out;
	}

	/**
	 * Staff say whether a visit lead's company is right. Wrong unlinks it, and stops the same
	 * connection being given that company again while the current answer lasts.
	 *
	 * @param array<string,mixed> $lead    Lead row.
	 * @param string              $verdict right or wrong.
	 * @param string              $note    One of NOTES, or ''.
	 * @return bool False when the lead has no company match to judge.
	 */
	public function judge( array $lead, string $verdict, string $note = '' ): bool {
		global $wpdb;
		if ( 'visit' !== $lead['source'] || empty( $lead['company_id'] ) || ! in_array( $verdict, array( 'right', 'wrong' ), true ) ) {
			return false;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$company = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'companies' ) . ' WHERE id = %d', $lead['company_id'] ), ARRAY_A );
		$session = $wpdb->get_row( $wpdb->prepare( 'SELECT id, ip_hash, company_id, company_confidence FROM ' . Schema::table_name( 'sessions' ) . ' WHERE id = %d', $lead['session_id'] ), ARRAY_A ) ?: array();
		// phpcs:enable
		if ( ! $company ) {
			return false;
		}
		$basis = $this->basis( $session, $company );
		if ( ! $session ) {
			$basis['certainty'] = self::LEVELS[ LeadClassifier::certainty_level( (string) $company['confidence'] ) ];
		}
		$this->record( 'staff', $verdict, $basis, $company, (int) ( $session['id'] ?? 0 ), (int) $lead['id'], 'wrong' === $verdict && in_array( $note, self::NOTES, true ) ? $note : '' );
		if ( 'wrong' === $verdict ) {
			$this->unlink( $session, $company );
			$wpdb->update( Schema::table_name( 'sales_leads' ), array( 'company_id' => null ), array( 'id' => (int) $lead['id'] ) );
		}
		return true;
	}

	/** Take a company off every visit from the same connection, and forget the answers that put it there. */
	private function unlink( array $session, array $company ): void {
		global $wpdb;
		$hash = (string) ( $session['ip_hash'] ?? '' );
		if ( ! $session ) {
			return;
		}
		$sessions = Schema::table_name( 'sessions' );
		$events   = Schema::table_name( 'events' );
		$cache    = Schema::table_name( 'enrichment_cache' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.id, (SELECT COUNT(*) FROM {$events} e WHERE e.session_id = s.id) AS events FROM {$sessions} s WHERE s.company_id = %d AND s.company_confidence <> 'confirmed' AND ( s.id = %d OR ( %s <> '' AND s.ip_hash = %s ) )", $company['id'], $session['id'], $hash, $hash ), ARRAY_A ) ?: array();
		$repo = new CompanyRepository();
		foreach ( $rows as $row ) {
			$wpdb->update( $sessions, array( 'company_id' => null, 'company_confidence' => 'ignore' ), array( 'id' => (int) $row['id'] ) );
			$repo->decrement_session_totals( (int) $company['id'], (int) $row['events'] );
		}
		if ( '' === $hash ) {
			return;
		}
		$wpdb->delete( Schema::table_name( 'ip_company_memory' ), array( 'ip_hash' => $hash, 'company_id' => (int) $company['id'] ) );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, response, company_name AS name, company_domain AS domain FROM {$cache} WHERE ip_hash = %s", $hash ), ARRAY_A ) ?: array() as $answer ) {
			$data = json_decode( (string) $answer['response'], true );
			if ( ! is_array( $data ) || ! self::same_company( $answer, array( 'name' => $company['name'], 'domain' => $company['domain'] ) ) ) {
				continue;
			}
			$data = array_merge( $data, array( 'company_name' => null, 'company_domain' => null, 'confidence' => 'ignore' ) );
			unset( $data['extra']['premises'], $data['extra']['organisation_id'] );
			$wpdb->update( $cache, array( 'response' => wp_json_encode( $data ), 'company_name' => null, 'company_domain' => null, 'confidence' => 'ignore' ), array( 'id' => (int) $answer['id'] ) );
		}
		// phpcs:enable
	}

	/**
	 * A visitor has said who they are. If the visit already carried a guess, note whether it was right.
	 *
	 * @param int    $session_id  Session ID.
	 * @param int    $guessed_id  Company the visit was matched to.
	 * @param string $confidence  How sure that match was.
	 * @param int    $declared_id Company the visitor gave.
	 */
	public function on_declared( $session_id, $guessed_id, $confidence, $declared_id ): void {
		global $wpdb;
		$rows    = array_column( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'companies' ) . ' WHERE id IN (%d, %d)', $guessed_id, $declared_id ), ARRAY_A ) ?: array(), null, 'id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$guessed = $rows[ (int) $guessed_id ] ?? null;
		$given   = $rows[ (int) $declared_id ] ?? null;
		// A network operator or an unsure answer never claimed to be the visitor's company.
		if ( ! $guessed || ! $given || ! LeadClassifier::certainty_level( (string) $confidence ) || in_array( (string) $guessed['type'], self::NETWORKS, true ) ) {
			return;
		}
		$hash  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ip_hash FROM ' . Schema::table_name( 'sessions' ) . ' WHERE id = %d', $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$basis = $this->basis( array( 'id' => $session_id, 'ip_hash' => $hash, 'company_confidence' => $confidence ), $guessed );
		$this->record( 'declared', self::same_company( $guessed, $given ) ? 'right' : 'wrong', $basis, $guessed, (int) $session_id, 0, '' );
	}

	private function record( string $source, string $verdict, array $basis, array $company, int $session_id, int $lead_id, string $note ): void {
		global $wpdb;
		// One verdict per source for each visit and company: changing your mind replaces it.
		$wpdb->replace(
			Schema::table_name( 'match_verdicts' ),
			array(
				'match_key'      => $source . ':' . ( $session_id ? 's' . $session_id : 'l' . $lead_id ) . ':' . (int) $company['id'],
				'verdict'        => $verdict,
				'verdict_source' => $source,
				'note_code'      => $note,
				'provider'       => substr( $basis['provider'] ?: 'unknown', 0, 100 ),
				'certainty'      => $basis['certainty'],
				'lead_id'        => $lead_id ?: null,
				'user_id'        => get_current_user_id() ?: null,
				'created_at'     => current_time( 'mysql', true ),
			)
		);
		/**
		 * Fires when a company match turns out right or wrong, so its provider can learn from it.
		 *
		 * @param string              $verdict right or wrong.
		 * @param string              $source  staff, or declared when the visitor said who they are.
		 * @param string              $provider Provider slug, or "memory".
		 * @param array<string,mixed> $extra   What the provider sent with its answer.
		 * @param string              $note    Why it is wrong: one of MatchEvidence::NOTES, or ''.
		 */
		do_action( 'ace_company_match_verdict', $verdict, $source, $basis['provider'], $basis['extra'], $note );
	}

	/**
	 * How each source of matches is doing, by how sure it was.
	 *
	 * @param int $days Length of the range in days, ending now.
	 * @return array<int,array<string,mixed>>
	 */
	public function accuracy( int $days ): array {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - max( 1, min( 366, $days ) ) * DAY_IN_SECONDS );
		$blank = array( 'answers' => 0, 'expired' => 0, 'staff_right' => 0, 'staff_wrong' => 0, 'declared_right' => 0, 'declared_wrong' => 0 );
		$out   = array();
		$slot  = static function ( string $provider, string $certainty ) use ( &$out, $blank ): string {
			$key         = $provider . '|' . $certainty;
			$out[ $key ] = $out[ $key ] ?? array( 'provider' => self::label( $provider ), 'certainty' => $certainty ) + $blank;
			return $key;
		};
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$answers = $wpdb->get_results( $wpdb->prepare( 'SELECT provider, confidence, COUNT(*) AS answers, SUM(expires_at < %s) AS expired FROM ' . Schema::table_name( 'enrichment_cache' ) . " WHERE created_at >= %s AND company_name <> '' GROUP BY provider, confidence", current_time( 'mysql', true ), $since ), ARRAY_A ) ?: array();
		$marks   = $wpdb->get_results( $wpdb->prepare( 'SELECT provider, certainty, verdict_source, verdict, COUNT(*) AS total FROM ' . Schema::table_name( 'match_verdicts' ) . ' WHERE created_at >= %s GROUP BY provider, certainty, verdict_source, verdict', $since ), ARRAY_A ) ?: array();
		// phpcs:enable
		foreach ( $answers as $row ) {
			$level = LeadClassifier::certainty_level( (string) $row['confidence'] );
			if ( $level ) {
				$key                     = $slot( (string) $row['provider'], self::LEVELS[ $level ] );
				$out[ $key ]['answers'] += (int) $row['answers'];
				$out[ $key ]['expired'] += (int) $row['expired'];
			}
		}
		foreach ( $marks as $row ) {
			$key = $slot( (string) $row['provider'], (string) $row['certainty'] );
			$out[ $key ][ $row['verdict_source'] . '_' . $row['verdict'] ] += (int) $row['total'];
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return array( $a['provider'], array_search( $b['certainty'], self::LEVELS, true ) ) <=> array( $b['provider'], array_search( $a['certainty'], self::LEVELS, true ) );
			}
		);
		return $out;
	}

	private static function label( string $provider ): string {
		if ( self::MEMORY === $provider ) {
			return __( 'What this connection told the site before', 'adaptive-customer-engagement' );
		}
		return (string) ( ProviderRegistry::extra_providers()[ $provider ]['label'] ?? $provider );
	}
}
