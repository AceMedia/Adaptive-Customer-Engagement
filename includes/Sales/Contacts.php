<?php
/**
 * The people at a company, gathered from what the site already holds: leads, forms, chats and orders.
 *
 * They are read each time, not copied, so erasing a lead or a form takes the person off the account too. Only what
 * somebody types in (a person added by hand, or a role) is stored.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

use ACE\AdaptiveCustomerEngagement\Database\Schema;
use ACE\AdaptiveCustomerEngagement\Tracking\FormCaptureService;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Contacts {
	private const MOST  = 50;
	private const ROLES = '/^(your[ _-]*)?(job([ _-]*(title|role))?|role|position)$/i';

	/** One person is one email address, or one phone number when there is no email. */
	private static function key( string $email, string $phone ): string {
		return strtolower( trim( $email ) ) ?: (string) preg_replace( '/\D/', '', $phone );
	}

	/**
	 * @param int[]    $ids     Company records in the account.
	 * @param string[] $domains Their web domains.
	 * @return array<int,array<string,mixed>> Most recently seen first.
	 */
	public function for_companies( array $ids, array $domains = array() ): array {
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$in     = implode( ',', $ids );
		$people = array();
		foreach ( $this->rows( 'SELECT contact_name AS name, contact_email AS email, contact_phone AS phone, created_at AS seen, source FROM ' . Schema::table_name( 'sales_leads' ) . " WHERE company_id IN ({$in}) AND (contact_email <> '' OR contact_phone <> '') ORDER BY id DESC LIMIT 200" ) as $row ) {
			$this->add( $people, $row, array( 'form' => 'form', 'order' => 'order', 'unpaid' => 'order', 'chat' => 'chat' )[ $row['source'] ] ?? 'lead' );
		}
		foreach ( $this->rows( 'SELECT contact_name AS name, contact_email AS email, contact_phone AS phone, created_at AS seen, fields FROM ' . Schema::table_name( 'form_submissions' ) . " WHERE company_id IN ({$in}) AND (contact_email <> '' OR contact_phone <> '') ORDER BY id DESC LIMIT 200" ) as $row ) {
			$this->add( $people, $row + array( 'role' => self::role( (string) $row['fields'] ) ), 'form' );
		}
		foreach ( $this->rows( 'SELECT contact_name AS name, contact_email AS email, contact_phone AS phone, last_message_at AS seen FROM ' . Schema::table_name( 'chat_conversations' ) . " WHERE company_id IN ({$in}) AND (contact_email <> '' OR contact_phone <> '') ORDER BY id DESC LIMIT 200" ) as $row ) {
			$this->add( $people, $row, 'chat' );
		}
		foreach ( $this->orders( array_filter( array_column( $people, 'email' ) ), $domains ) as $row ) {
			$this->add( $people, $row, 'order' );
		}
		foreach ( $this->rows( 'SELECT id, name, role, email, phone, created_at AS seen FROM ' . Schema::table_name( 'contacts' ) . " WHERE company_id IN ({$in}) ORDER BY id LIMIT 200" ) as $row ) {
			$key = self::key( (string) $row['email'], (string) $row['phone'] ) ?: 'id' . $row['id'];
			if ( isset( $people[ $key ] ) ) {
				// What somebody typed wins over what a form said. The dates stay those of the real contact.
				$people[ $key ] = array_merge( $people[ $key ], array_filter( array( 'name' => $row['name'], 'role' => $row['role'], 'phone' => $row['phone'] ), 'strlen' ), array( 'id' => (int) $row['id'] ) );
			} else {
				$this->add( $people, $row, 'added', $key );
				$people[ $key ]['id'] = (int) $row['id'];
			}
		}
		$people = array_values( $people );
		usort( $people, static function ( array $a, array $b ): int { return strcmp( $b['seen'], $a['seen'] ); } );
		return array_slice( $people, 0, self::MOST );
	}

	private function rows( string $sql ): array {
		global $wpdb;
		return $wpdb->get_results( $sql, ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private function add( array &$people, array $row, string $source, string $key = '' ): void {
		$key = $key ?: self::key( (string) $row['email'], (string) $row['phone'] );
		if ( '' === $key ) {
			return;
		}
		$old = $people[ $key ] ?? array( 'id' => 0, 'name' => '', 'role' => '', 'email' => '', 'phone' => '', 'first' => (string) $row['seen'], 'seen' => '', 'sources' => array() );
		foreach ( array( 'name', 'role', 'email', 'phone' ) as $field ) {
			$old[ $field ] = $old[ $field ] ?: trim( (string) ( $row[ $field ] ?? '' ) );
		}
		$old['first']   = min( $old['first'], (string) $row['seen'] );
		$old['seen']    = max( $old['seen'], (string) $row['seen'] );
		$old['sources'] = array_values( array_unique( array_merge( $old['sources'], array( $source ) ) ) );
		$people[ $key ] = $old;
	}

	/** The job title a form asked for, if it did. */
	private static function role( string $fields ): string {
		$found = '';
		$walk  = static function ( $value, $name ) use ( &$found ): void {
			if ( '' === $found && is_string( $value ) && preg_match( self::ROLES, trim( (string) $name ) ) ) {
				$found = mb_substr( sanitize_text_field( $value ), 0, 100 );
			}
		};
		foreach ( (array) json_decode( $fields, true ) as $name => $value ) {
			if ( is_array( $value ) && isset( $value['value'] ) && ( isset( $value['label'] ) || isset( $value['name'] ) ) ) {
				$walk( $value['value'], $value['label'] ?? $value['name'] );
				$walk( $value['value'], $value['name'] ?? '' );
			} else {
				$walk( $value, $name );
			}
		}
		return $found;
	}

	/** Who placed orders, by an address already on the account or one at the company's own domain. */
	private function orders( array $emails, array $domains ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_orders';
		if ( ! class_exists( 'WooCommerce' ) || ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}
		$where = array();
		foreach ( array_slice( array_unique( $emails ), 0, 50 ) as $email ) {
			$where[] = $wpdb->prepare( 'o.billing_email = %s', $email );
		}
		foreach ( array_unique( $domains ) as $domain ) {
			$domain = preg_replace( '/^www\./', '', strtolower( trim( (string) $domain ) ) );
			if ( '' !== $domain && ! in_array( $domain, FormCaptureService::GENERIC_EMAIL_DOMAINS, true ) ) {
				$where[] = $wpdb->prepare( 'o.billing_email LIKE %s', '%@' . $wpdb->esc_like( $domain ) );
			}
		}
		return $where ? $this->rows( "SELECT TRIM(CONCAT_WS(' ', a.first_name, a.last_name)) AS name, o.billing_email AS email, a.phone, o.date_created_gmt AS seen FROM {$table} o LEFT JOIN {$wpdb->prefix}wc_order_addresses a ON a.order_id = o.id AND a.address_type = 'billing' WHERE o.type = 'shop_order' AND o.status IN ('wc-processing', 'wc-completed', 'wc-on-hold') AND (" . implode( ' OR ', $where ) . ') ORDER BY o.id DESC LIMIT 200' ) : array();
	}

	/**
	 * Add a person, or save a role and name for one already shown.
	 *
	 * @param int[]                                                                 $members Company records in the account.
	 * @param array{id?:mixed,name?:mixed,role?:mixed,email?:mixed,phone?:mixed} $data
	 * @return int|WP_Error
	 */
	public function save( array $members, array $data ) {
		global $wpdb;
		$row = array(
			'name'  => mb_substr( sanitize_text_field( (string) ( $data['name'] ?? '' ) ), 0, 150 ),
			'role'  => mb_substr( sanitize_text_field( (string) ( $data['role'] ?? '' ) ), 0, 100 ),
			'email' => strtolower( sanitize_email( (string) ( $data['email'] ?? '' ) ) ),
			'phone' => mb_substr( sanitize_text_field( (string) ( $data['phone'] ?? '' ) ), 0, 50 ),
		);
		if ( '' !== trim( (string) ( $data['email'] ?? '' ) ) && '' === $row['email'] ) {
			return new WP_Error( 'ace_contact_email', __( 'That email address does not look right.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		if ( '' === $row['name'] . $row['email'] . $row['phone'] ) {
			return new WP_Error( 'ace_contact_empty', __( 'Add a name, an email address or a phone number.', 'adaptive-customer-engagement' ), array( 'status' => 400 ) );
		}
		$table = Schema::table_name( 'contacts' );
		$in    = implode( ',', array_map( 'absint', $members ) ) ?: '0';
		$key   = self::key( $row['email'], $row['phone'] );
		$id    = 0;
		foreach ( $this->rows( "SELECT id, email, phone FROM {$table} WHERE company_id IN ({$in})" ) as $old ) {
			// Saving the same person twice changes the one row.
			if ( absint( $data['id'] ?? 0 ) === (int) $old['id'] || ( '' !== $key && self::key( (string) $old['email'], (string) $old['phone'] ) === $key ) ) {
				$id = (int) $old['id'];
				break;
			}
		}
		$row['updated_at'] = current_time( 'mysql', true );
		$done              = $id ? $wpdb->update( $table, $row, array( 'id' => $id ) ) : $wpdb->insert( $table, $row + array( 'company_id' => (int) $members[0], 'added_by' => get_current_user_id(), 'created_at' => $row['updated_at'] ) );
		return false === $done ? new WP_Error( 'ace_contact_save', __( 'That person could not be saved. Try again.', 'adaptive-customer-engagement' ), array( 'status' => 500 ) ) : ( $id ?: (int) $wpdb->insert_id );
	}

	/** Forget what was typed in. A person who also sent a form or placed an order is still shown from that. */
	public function remove( array $members, int $id ): bool {
		global $wpdb;
		$in = implode( ',', array_map( 'absint', $members ) ) ?: '0';
		return (bool) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table_name( 'contacts' ) . " WHERE id = %d AND company_id IN ({$in})", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
