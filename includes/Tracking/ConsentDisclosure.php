<?php
/**
 * Tells cookie banners and WordPress's privacy guide what this plugin stores, so a visitor accepts it with everything else.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement\Tracking;

use ACE\AdaptiveCustomerEngagement\Settings;

defined( 'ABSPATH' ) || exit;

final class ConsentDisclosure {
	public function register(): void {
		add_filter( 'ace_consent_services', array( $this, 'services' ) );
		add_filter( 'wp_consent_api_registered_' . plugin_basename( ACE_ADAPTIVE_CUSTOMER_ENGAGEMENT_PLUGIN_DIR . 'adaptive-customer-engagement.php' ), '__return_true' );
		add_action( 'init', array( $this, 'consent_api' ), 20 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', static function ( $order ) {
			do_action( 'ace_business_declaration_withdrawn', 'order', (string) $order->get_id() );
		} );
		add_action( 'admin_init', array( $this, 'policy' ) );
		add_shortcode( 'ace_lookup_opt_out', array( $this, 'opt_out' ) );
	}

	/** The banner category that covers tracking: analytics, unless a site files it elsewhere. */
	public static function category(): string {
		return 'marketing' === apply_filters( 'ace_engagement_consent_category', 'analytics' ) ? 'marketing' : 'analytics';
	}

	/**
	 * The rule where this visitor is: optin (ask first), business (ask first, but the business lookup is
	 * allowed) or optout (on until refused). Ask first unless something on the site knows better.
	 */
	public static function rule(): string {
		$rule = apply_filters( 'ace_engagement_visitor_rule', class_exists( '\Ace_Consent_Region' ) ? \Ace_Consent_Region::rule() : 'optin' );
		return in_array( $rule, array( 'business', 'optout' ), true ) ? $rule : 'optin';
	}

	/**
	 * The visitor's own answer, read from the banner's cookie on this request: true or false, or null when they
	 * have not answered or the banner is one we cannot read here. An existing visit is not an answer.
	 *
	 * @param string $category Banner category. Empty for the one visits are filed under.
	 */
	public static function answer( string $category = '' ): ?bool {
		$category = '' !== $category ? $category : self::category();
		$cookie   = static function ( string $name ): ?string { return '' !== $name && isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : null; };
		$own      = class_exists( '\Ace_Consent_Settings' ) ? $cookie( (string) \Ace_Consent_Settings::get()['cookie_name'] ) : null;
		if ( null !== $own ) {
			return in_array( $category, explode( ',', $own ), true );
		}
		$answer = null;
		$other  = class_exists( '\Ace_Consent_Settings' ) ? null : $cookie( 'cookieyes-consent' );
		if ( null !== $other && preg_match( '/(^|,)action:yes(,|$)/', $other ) ) {
			$answer = in_array( ( 'marketing' === $category ? 'advertisement' : $category ) . ':yes', explode( ',', $other ), true );
		}
		/** For a banner this plugin cannot read: return true or false for the visitor's own answer. */
		$answer = apply_filters( 'ace_engagement_visitor_answer', $answer, $category );
		return is_bool( $answer ) ? $answer : null;
	}

	/** Whether this visit is tracked because of where the visitor is, not because they accepted. */
	public static function by_region_only(): bool {
		return 'optout' === self::rule() && true !== self::answer();
	}

	/**
	 * Offer a business that named itself on a tracked visit to an add-on that improves matching. Nothing about
	 * the person is included, and nothing is offered without an accept.
	 *
	 * @param string               $source  form or order.
	 * @param string               $ref     The record's ID, so it can be withdrawn.
	 * @param string               $ip      The visitor's address.
	 * @param string               $name    Business name as typed.
	 * @param string               $domain  Business email domain, never a public mailbox.
	 * @param string               $person  The contact's name, to leave out a business named after them.
	 * @param array<string,string> $address Business address, if given.
	 */
	public static function declare_business( string $source, string $ref, string $ip, string $name, string $domain, string $person, array $address = array() ): void {
		$plain = static function ( string $text ): string { return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', strtolower( $text ) ) ); };
		if ( '' === $plain( $name ) || $plain( $name ) === $plain( $person ) || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE )
			|| ( new Privacy() )->should_respect_dnt() || isset( $_COOKIE['ace_no_lookup'] ) || true !== self::answer() || true !== self::answer( (string) apply_filters( 'ace_business_declared_category', self::category() ) ) ) {
			return;
		}
		// A domain that is the person's own name says who they are, not where they work.
		$own = str_replace( ' ', '', $plain( $person ) );
		if ( strlen( $own ) > 4 && false !== strpos( str_replace( ' ', '', $plain( $domain ) ), $own ) ) {
			$domain = '';
		}
		/** Fires when a visitor who accepted tracking names the business they are from. */
		do_action( 'ace_business_declared', array( 'source' => $source, 'ref' => $ref, 'ip' => $ip, 'name' => $name, 'domain' => $domain, 'address' => $address ) );
	}

	/** Whether the site has a banner this plugin can ask. A theme with its own banner can answer the filter. */
	public static function has_banner(): bool {
		return (bool) apply_filters( 'ace_engagement_has_consent_banner', class_exists( '\Ace_Consent_Frontend' ) || function_exists( 'wp_has_consent' ) || defined( 'CKY_VERSION' ) );
	}

	/** @return array<int,array{id:string,category:string,cookies:string[],provider:string,purpose:string,lasts:string}> */
	public static function rows(): array {
		$settings = Settings::get();
		$track    = $settings['tracking'];
		$rows     = array();
		if ( ! empty( $settings['enabled'] ) ) {
			$rows[] = array(
				'id'       => 'engagement-visits',
				'category' => self::category(),
				'cookies'  => array( (string) $track['cookie_name'], (string) $track['visitor_cookie_name'], 'ace_wc_interest_v1' ),
				'provider' => get_bloginfo( 'name' ),
				'purpose'  => __( 'Remembers your visit, the pages and products you look at, and which business a visit may have come from, so our sales team can respond to interest.', 'adaptive-customer-engagement' ),
				/* translators: 1: minutes, 2: days */
				'lasts'    => sprintf( __( '%1$d minutes for a visit, %2$d days for a returning visitor', 'adaptive-customer-engagement' ), (int) $track['session_lifetime_minutes'], (int) $track['visitor_lifetime_days'] ),
			);
		}
		if ( ! empty( $settings['ai_agent']['enabled'] ) && ! empty( $settings['ai_agent']['frontend_chat_enabled'] ) ) {
			$rows[] = array(
				'id'       => 'engagement-chat',
				'category' => 'necessary',
				'cookies'  => array( 'ace_ai_*' ),
				'provider' => get_bloginfo( 'name' ),
				'purpose'  => __( 'Keeps your place in a chat you have opened. Held in your browser.', 'adaptive-customer-engagement' ),
				'lasts'    => __( 'Until you end the chat or clear your browser', 'adaptive-customer-engagement' ),
			);
		}
		if ( self::looks_up_without_consent() ) {
			$rows[] = array(
				'id'       => 'engagement-opt-out',
				'category' => 'necessary',
				'cookies'  => array( 'ace_no_lookup' ),
				'provider' => get_bloginfo( 'name' ),
				'purpose'  => __( 'Remembers that you asked us not to look up which business you are visiting from. Set only if you ask.', 'adaptive-customer-engagement' ),
				'lasts'    => __( '1 year', 'adaptive-customer-engagement' ),
			);
		}
		return $rows;
	}

	private static function looks_up_without_consent(): bool {
		$settings = Settings::get();
		return ! empty( $settings['enabled'] ) && 'business' === $settings['tracking']['without_consent'];
	}

	/** [ace_lookup_opt_out]: a button that stops the business lookup in this browser. */
	public function opt_out(): string {
		return sprintf(
			'<button type="button" class="wp-element-button" onclick="%1$s">%2$s</button>',
			esc_attr( 'document.cookie="ace_no_lookup=1; path=/; max-age=31536000; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"");this.disabled=true;this.textContent=' . wp_json_encode( __( 'Done. We will not look up your business without your permission.', 'adaptive-customer-engagement' ) ) ),
			esc_html__( 'Do not look up my business', 'adaptive-customer-engagement' )
		);
	}

	public function services( $services ): array {
		return array_merge( (array) $services, self::rows() );
	}

	public function consent_api(): void {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		$kinds = array( 'necessary' => 'functional', 'analytics' => 'statistics', 'marketing' => 'marketing' );
		foreach ( self::rows() as $row ) {
			foreach ( $row['cookies'] as $cookie ) {
				wp_add_cookie_info( $cookie, 'Adaptive Customer Engagement', $kinds[ $row['category'] ], $row['lasts'], $row['purpose'] );
			}
		}
	}

	/** Suggested wording under Settings > Privacy > Policy Guide. The site owner edits and publishes it. */
	public function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$keep = Settings::get()['privacy'];
		/* translators: %d: number of days */
		$days = static function ( string $key ) use ( $keep ): string { return sprintf( _n( '%d day', '%d days', (int) $keep[ $key ], 'adaptive-customer-engagement' ), (int) $keep[ $key ] ); };
		$text = array(
			__( 'Visits to this website', 'adaptive-customer-engagement' ) => array(
				__( 'If you accept analytics cookies, we record the pages and products you look at and how you reached us. We also use your IP address to work out which business or organisation, if any, the visit may have come from. We do not use it to work out who you are.', 'adaptive-customer-engagement' ),
				__( 'We compare it with network records and public business registers, through a specialist lookup service. The answer is a business name and is sometimes a best guess.', 'adaptive-customer-engagement' ),
				self::looks_up_without_consent()
					? __( 'If you do not accept, we do not set these cookies or record the pages you look at. We may still use your IP address, at most once a day, to check whether the connection belongs to a business, and keep only the name of the business and that it visited. We rely on our legitimate interest in knowing which businesses are interested in what we sell. You can object with this button: [ace_lookup_opt_out]. We never do this if your browser asks not to be tracked.', 'adaptive-customer-engagement' )
					: __( 'If you do not accept, or your browser asks not to be tracked, none of this happens.', 'adaptive-customer-engagement' ),
				/* translators: 1: IP address retention, 2: visit retention */
				sprintf( __( 'We keep full IP addresses for %1$s and visit records for %2$s.', 'adaptive-customer-engagement' ), $days( 'raw_ip_retention_days' ), $days( 'session_retention_days' ) ),
			),
			__( 'Enquiries, orders and business contacts', 'adaptive-customer-engagement' ) => array(
				__( 'When you contact us or order from us on behalf of a business, we keep your name, role and contact details with that business\'s record, so we can answer and look after the account. We may add public facts about the business itself, such as its registered address, industry and company status.', 'adaptive-customer-engagement' ),
				/* translators: %s: how long form submissions are kept */
				sprintf( __( 'We keep form submissions for %s. [Say here how long you keep enquiries, orders and customer records.]', 'adaptive-customer-engagement' ), $days( 'form_retention_days' ) ),
				__( '[Say here which lawful basis you rely on. For business enquiries this is often legitimate interests, which needs a short written assessment.]', 'adaptive-customer-engagement' ),
			),
			__( 'Your choices', 'adaptive-customer-engagement' ) => array(
				__( 'You can change your cookie choice at any time. You can ask for a copy of your details, ask us to correct or delete them, or object to how we use them, including any sales contact. [Add your contact details, and your regulator\'s.]', 'adaptive-customer-engagement' ),
			),
		);
		$html = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested wording. Check it against how you really use the plugin, and take advice if you are unsure.', 'adaptive-customer-engagement' ) . '</p>';
		foreach ( $text as $title => $paragraphs ) {
			$html .= '<h3>' . esc_html( $title ) . '</h3><p>' . implode( '</p><p>', array_map( 'esc_html', $paragraphs ) ) . '</p>';
		}
		wp_add_privacy_policy_content( 'Adaptive Customer Engagement', wp_kses_post( $html ) );
	}
}
