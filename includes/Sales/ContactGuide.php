<?php
/**
 * What to know before contacting a business that has not been in touch: the rules where it is, and a line that
 * says where its details came from. Off until a site fills it in.
 *
 * This is a prompt for staff, not legal advice. Anywhere it does not know, it says to get permission first.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Sales;

defined( 'ABSPATH' ) || exit;

final class ContactGuide {
	/** @return array{on:bool,address:string,privacy_url:string} */
	public static function clean( $data ): array {
		$data = is_array( $data ) ? $data : array();
		return array(
			'on'          => ! empty( $data['on'] ),
			'address'     => sanitize_text_field( (string) ( $data['address'] ?? '' ) ),
			'privacy_url' => esc_url_raw( (string) ( $data['privacy_url'] ?? '' ), array( 'https', 'http' ) ),
		);
	}

	/**
	 * @param string              $business Name of the business.
	 * @param string              $country  Two letter country code, or empty when unknown.
	 * @param array<string,mixed> $source   The prospect source it came from.
	 * @return array{rules:array<int,string>,line:string}|null Null while switched off or not filled in.
	 */
	public static function for_business( string $business, string $country, array $source ): ?array {
		$set = self::clean( Prospects::settings()['contact'] ?? array() );
		if ( ! $set['on'] || '' === $set['address'] || '' === $set['privacy_url'] ) {
			return null;
		}
		$origin = sanitize_text_field( (string) ( $source['origin'] ?? '' ) );
		// With no known origin there is no line: it must never guess where the details came from.
		$line   = '' === $origin ? '' : sprintf(
			/* translators: 1: business name, 2: where its details came from, 3: this site's name, 4: postal address, 5: link */
			__( 'We found %1$s through %2$s. We are %3$s, %4$s. You can read how we use business details at %5$s. If you would rather not hear from us, tell us and we will not contact you again.', 'adaptive-customer-engagement' ),
			$business,
			$origin,
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$set['address'],
			$set['privacy_url']
		);
		$country = strtoupper( $country );
		return array(
			/** The rules shown for a country, so a site can put its own adviser's wording here. */
			'rules' => array_values( array_filter( (array) apply_filters( 'ace_contact_rules', self::rules( $country ), $country ), 'is_string' ) ),
			'line'  => (string) apply_filters( 'ace_contact_line', $line, $business, $country ),
		);
	}

	/** @return array<int,string> */
	private static function rules( string $country ): array {
		$always = array(
			__( 'Say who you are and where you found them in the first message. If they ask for the exact source, tell them.', 'adaptive-customer-engagement' ),
			__( 'If they ask you to stop, press Do not contact.', 'adaptive-customer-engagement' ),
		);
		$here   = array(
			'GB' => array(
				__( 'You can email a limited company or other corporate body without asking first. Sole traders and some partnerships must agree first. If you are not sure which it is, treat it as a sole trader.', 'adaptive-customer-engagement' ),
				__( 'Before you call, check the number against both Telephone Preference Service lists, TPS and CTPS.', 'adaptive-customer-engagement' ),
				__( 'If you hold a named person\'s details, tell them where you got them in your first message, and within a month at the latest.', 'adaptive-customer-engagement' ),
			),
			'US' => array(
				__( 'You can email without asking first, but the subject must be honest, and the message must say it is an advert, give your postal address and say how to opt out. Act on an opt-out within 10 business days.', 'adaptive-customer-engagement' ),
				__( 'Calls and texts have stricter rules, and some states add their own. Check before you call.', 'adaptive-customer-engagement' ),
			),
			'CA' => array(
				__( 'Get permission before you email. The narrow exception is an address the business itself has published, with no note refusing such messages, where yours is about the person\'s work there. Keep a record of where you saw it.', 'adaptive-customer-engagement' ),
			),
			'DE' => array(
				__( 'Get clear permission before you email, even for a business.', 'adaptive-customer-engagement' ),
				__( 'Only call a business when you have good reason to think it would want the call. Keep a note of the reason.', 'adaptive-customer-engagement' ),
			),
			'FR' => array(
				__( 'You can email someone at work if you tell them first how you use their details and let them say no. Keep it relevant to their job.', 'adaptive-customer-engagement' ),
			),
			'NL' => array(
				__( 'Get permission before you email.', 'adaptive-customer-engagement' ),
				__( 'You can call a company with its own legal status, such as a BV or NV. Sole traders and partnerships must agree first.', 'adaptive-customer-engagement' ),
			),
			'NZ' => array(
				__( 'Get permission before you email. An address the business has published can count, if there is no note refusing such messages and yours is about the person\'s work there. Keep a record of where you saw it.', 'adaptive-customer-engagement' ),
				__( 'Act on a request to stop within 5 working days.', 'adaptive-customer-engagement' ),
			),
		);
		return array_merge( $here[ $country ] ?? array( __( 'We have no checked rules for this country. Get permission before you email or call, or take advice first.', 'adaptive-customer-engagement' ) ), $always );
	}
}
