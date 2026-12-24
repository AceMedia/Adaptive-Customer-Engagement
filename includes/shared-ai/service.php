<?php
/** Site/network connection policy. No account credentials are scoped to WP users. */
namespace AceMedia\SharedAI\V1;
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/oauth.php';
require_once __DIR__ . '/responses.php';
require_once __DIR__ . '/session.php';
final class Service {
	const OPTION = 'acemedia_ai_connection_v1';
	const PROVIDERS = array( 'api_key', 'chatgpt', 'codex', 'claude', 'wordpress' );
	/** Providers that sign in to a subscription; images and voice use an API key stored alongside. */
	const SUBSCRIPTIONS = array( 'chatgpt', 'codex', 'claude' );
	/** Command-line tools a host runner can provide. */
	const CLIS = array( 'codex', 'claude' );
	private $force_network;
	public function __construct( bool $force_network = false ) { $this->force_network = $force_network; }

	/** A legacy consumer can already own a connection in this scope. Keep updates and sign-out on that record. */
	private function record_option( bool $network, ?int $network_id = null ): string {
		$id = $network ? ( $network_id ?? get_current_network_id() ) : 0;
		$current = $network ? get_network_option( $id, self::OPTION, null ) : get_option( self::OPTION, null );
		if ( null !== $current ) { return self::OPTION; }
		$legacy = 'ace_ai_connection_v1';
		$existing = $network ? get_network_option( $id, $legacy, null ) : get_option( $legacy, null );
		return null !== $existing ? $legacy : self::OPTION;
	}

	/** The site owner's WordPress-wide AI switch (WP_AI_SUPPORT / wp_supports_ai) turns off every provider here too. */
	public static function ai_switched_off(): bool {
		return function_exists( 'wp_supports_ai' ) && ! wp_supports_ai();
	}

	/** Re-resolve on every call: switch_to_blog() and cron must not reuse another site's state. */
	public function resolve(): array {
		if ( self::ai_switched_off() ) {
			return array( 'status' => 'switched_off', 'scope' => 'site', 'mode' => 'switched_off' );
		}
		$site = $this->force_network ? null : get_option( $this->record_option( false ), null );
		$network_id = is_multisite() ? (int) get_site( get_current_blog_id() )->network_id : 0;
		$network = is_multisite() ? get_network_option( $network_id, $this->record_option( true, $network_id ), null ) : null;
		return self::resolve_records( $site, $network, is_multisite(), time() );
	}

	/** Pure policy also used by regression checks. Secrets remain internal to server-side consumers. */
	public static function resolve_records( $site, $network, bool $multisite, int $now ): array {
		if ( null === $site && null === $network ) {
			return array( 'status' => 'unmanaged', 'scope' => 'site', 'mode' => 'legacy' );
		}
		$mode = is_array( $site ) ? ( $site['mode'] ?? 'disabled' ) : 'inherit';
		$scope = 'site';
		if ( 'disabled' === $mode ) {
			return array( 'status' => 'disabled', 'scope' => $scope, 'mode' => $mode );
		}
		if ( 'inherit' === $mode && $multisite ) {
			$scope = 'network';
			$record = $network;
		} elseif ( 'own' === $mode ) {
			$record = $site;
		} else {
			return array( 'status' => 'unavailable', 'scope' => $scope, 'mode' => $mode );
		}
		$base = array( 'scope' => $scope, 'mode' => $mode );
		if ( is_array( $record ) && 'disabled' === ( $record['mode'] ?? '' ) ) {
			return $base + array( 'status' => 'disabled' );
		}
		if ( ! is_array( $record ) || 'own' !== ( $record['mode'] ?? '' ) ) {
			return $base + array( 'status' => 'unavailable' );
		}
		if ( ! empty( $record['expires_at'] ) && $now >= (int) $record['expires_at'] ) {
			return $base + array( 'status' => 'expired' );
		}
		if ( ! in_array( $record['provider'] ?? '', self::PROVIDERS, true ) ) {
			return $base + array( 'status' => 'unsupported' );
		}
		if ( ! is_array( $record['features'] ?? null ) || ( ! in_array( $record['provider'], array( 'codex', 'claude', 'wordpress' ), true ) && ( ! is_string( $record['secret'] ?? null ) || '' === $record['secret'] ) ) ) {
			return $base + array( 'status' => 'disconnected' );
		}
		return $base + array( 'status' => 'configured', 'record' => $record );
	}

	/** No secret material in UI, REST or logs. Configured does not imply verified by OpenAI. */
	public function status(): array {
		$resolved = $this->resolve();
		$resolved['provider'] = $resolved['record']['provider'] ?? '';
		$resolved['account_label'] = $resolved['record']['account_label'] ?? '';
		$resolved['model'] = $resolved['record']['model'] ?? '';
		unset( $resolved['record'] );
		return $resolved;
	}

	/** Existing explicit plugin settings continue only before shared management is configured. */
	public function api_key( string $feature, string $legacy = '' ) {
		$resolved = $this->resolve();
		if ( 'switched_off' === $resolved['status'] ) {
			return new \WP_Error( 'acemedia_ai_switched_off', 'AI features are switched off for this site in WordPress.' );
		}
		if ( 'unmanaged' === $resolved['status'] ) {
			return $legacy;
		}
		if ( 'configured' !== $resolved['status'] ) {
			return new \WP_Error( 'acemedia_ai_' . $resolved['status'], 'The shared Ace AI connection is ' . $resolved['status'] . '. Check Ace AI connection settings.' );
		}
		if ( 'wordpress' === ( $resolved['record']['provider'] ?? '' ) ) {
			return new \WP_Error( 'acemedia_ai_wordpress_transport', 'Use the WordPress AI Client for text. Images and voice are not enabled by this connection.' );
		}
		$subscription = in_array( $resolved['record']['provider'] ?? '', self::SUBSCRIPTIONS, true );
		if ( $subscription && 'text' === $feature ) {
			return new \WP_Error( 'acemedia_ai_subscription_transport', 'Use the signed-in text connection for this request.' );
		}
		if ( ! in_array( $feature, $resolved['record']['features'] ?? array(), true ) ) {
			return new \WP_Error( 'acemedia_ai_feature_disabled', 'This AI feature is not enabled for the selected connection.' );
		}
		if ( $subscription ) {
			// Text comes from the ChatGPT sign-in; images and voice use the API key stored alongside it.
			if ( ! is_string( $resolved['record']['api_secret'] ?? null ) || '' === $resolved['record']['api_secret'] ) {
				return new \WP_Error( 'acemedia_ai_key_required', 'Images and voice need an OpenAI API key alongside the text sign-in. Add one in Ace AI connection settings.' );
			}
			return $this->decrypt( $resolved['record']['api_secret'] );
		}
		return $this->decrypt( $resolved['record']['secret'] );
	}

	public function save( string $mode, string $key, array $features, bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) || ( $network && ! is_multisite() ) ) {
			return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' );
		}
		$allowed = $network || ! is_multisite() ? array( 'wordpress', 'claude', 'own', 'disabled' ) : array( 'inherit', 'wordpress', 'claude', 'own', 'disabled' );
		if ( ! in_array( $mode, $allowed, true ) ) {
			return new \WP_Error( 'acemedia_ai_invalid_mode', 'Choose an available connection mode.' );
		}
		$record = array( 'mode' => $mode, 'updated_at' => time() );
		if ( 'wordpress' === $mode ) {
			$record = array( 'mode' => 'own', 'provider' => 'wordpress', 'features' => array_values( array_intersect( array( 'text' ), $features ) ), 'updated_at' => time() );
		}
		$option = $this->record_option( $network );
		if ( 'claude' === $mode ) {
			return $this->claude_connect( $features, $network );
		}
		if ( 'own' === $mode ) {
			$old = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
			if ( in_array( $old['provider'] ?? '', self::SUBSCRIPTIONS, true ) ) {
				// Signed-in scope: keep the signed-in text connection and record which extra features its API key may provide.
				$record = $old; $record['mode'] = 'own'; $record['updated_at'] = time();
				$record['features'] = self::subscription_features( $features );
				if ( '' !== $key ) {
					if ( ! preg_match( '/^sk-[A-Za-z0-9_-]+$/D', $key ) ) { return new \WP_Error( 'acemedia_ai_invalid_key', 'Enter a valid OpenAI API key.' ); }
					$secret = $this->encrypt( $key ); if ( is_wp_error( $secret ) ) { return $secret; }
					$record['api_secret'] = $secret;
				}
				if ( $network ) { update_network_option( get_current_network_id(), $option, $record ); } else { update_option( $option, $record, false ); }
				return true;
			}
			if ( '' === $key ) {
				$secret = 'api_key' === ( $old['provider'] ?? '' ) ? ( $old['secret'] ?? '' ) : '';
			} else {
				if ( ! preg_match( '/^sk-[A-Za-z0-9_-]+$/D', $key ) ) {
					return new \WP_Error( 'acemedia_ai_invalid_key', 'Enter a valid OpenAI API key.' );
				}
				$secret = $this->encrypt( $key );
				if ( is_wp_error( $secret ) ) { return $secret; }
			}
			$record += array( 'provider' => 'api_key', 'secret' => $secret, 'features' => array_values( array_intersect( array( 'text', 'images', 'audio' ), $features ) ) );
		}
		if ( $network ) {
			update_network_option( get_current_network_id(), $option, $record );
		} else {
			update_option( $option, $record, false );
		}
		$saved = $network ? get_network_option( get_current_network_id(), $option, null ) : get_option( $option, null );
		return $saved === $record ? true : new \WP_Error( 'acemedia_ai_save_failed', 'The connection settings could not be saved.' );
	}


	/** Text is always provided by the sign-in; images and voice are opt-in extras backed by the API key. */
	private static function subscription_features( array $features ): array {
		return array_values( array_unique( array_merge( array( 'text' ), array_intersect( array( 'images', 'audio' ), array_filter( $features, 'is_string' ) ) ) ) );
	}
	/** Does this scope's signed-in record still need an API key for the extra features it has ticked? */
	public function subscription_key_missing( bool $network = false ): bool {
		$option = $this->record_option( $network );
		$r = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
		return is_array( $r ) && in_array( $r['provider'] ?? '', self::SUBSCRIPTIONS, true ) && array_diff( $r['features'] ?? array(), array( 'text' ) ) && empty( $r['api_secret'] );
	}
	public function subscription_selected(): bool {
		$r = $this->resolve();
		return in_array( $r['record']['provider'] ?? '', array( 'chatgpt', 'codex', 'claude', 'wordpress' ), true );
	}
	public function disconnect_subscription( bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' ); }
		$option = $this->record_option( $network );
		$record = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
		$confirmed = false;
		if ( in_array( $record['provider'] ?? '', self::CLIS, true ) ) {
			$confirmed = ! is_wp_error( $this->cli_run( $record['provider'], 'logout', $this->codex_scope( $network ) ) );
		} elseif ( 'chatgpt' === ( $record['provider'] ?? '' ) ) {
			$plain = $this->decrypt( $record['secret'] ?? '' ); $tokens = is_wp_error( $plain ) ? array() : json_decode( $plain, true );
			if ( ! empty( $tokens['refresh_token'] ) && ! empty( $tokens['client_id'] ) ) {
				$r = wp_remote_post( 'https://auth.openai.com/api/accounts/oauth/revoke', array( 'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 8192, 'body' => array( 'token' => $tokens['refresh_token'], 'token_type_hint' => 'refresh_token', 'client_id' => $tokens['client_id'] ) ) );
				$confirmed = ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r );
			}
		}
		$disabled = array( 'mode' => 'disabled', 'updated_at' => time() );
		if ( ! empty( $record['api_secret'] ) ) { $disabled += array( 'api_secret' => $record['api_secret'], 'features' => $record['features'] ?? array( 'text' ) ); } // Kept for the next sign-in.
		if ( $network ) { update_network_option( get_current_network_id(), $option, $disabled ); } else { update_option( $option, $disabled, false ); }
		return $confirmed ? true : new \WP_Error( 'acemedia_ai_revocation_unconfirmed', 'Disconnected locally. Remote revocation was not confirmed; disconnect the app in ChatGPT settings as well.' );
	}

	/* ---- Command-line AI on this server: Codex CLI and Claude Code, run by a host-provided runner. ---- */

	/**
	 * Whether a runner for this command-line tool is registered. This library never runs programs itself:
	 * a site owner who wants Codex CLI or Claude Code adds a runner on the `acemedia_ai_cli_runner` filter
	 * (or, for Codex only, the older `acemedia_ai_codex_runner` filter). See the connection page for steps.
	 */
	public function cli_available( string $cli ): bool {
		if ( ! in_array( $cli, self::CLIS, true ) ) { return false; }
		return (bool) has_filter( 'acemedia_ai_cli_runner' ) || ( 'codex' === $cli && (bool) has_filter( 'acemedia_ai_codex_runner' ) );
	}
	public function codex_available(): bool {
		return $this->cli_available( 'codex' );
	}
	/** One CLI home per WordPress scope, so a site's own connection never shares the network's account. */
	public function codex_scope( bool $network ): string {
		return $network ? 'network-' . (int) get_current_network_id() : 'site-' . (int) get_current_blog_id();
	}
	/**
	 * Hand a request to the host-provided runner.
	 *
	 * Filter `acemedia_ai_cli_runner( null, $cli, $sub, $scope, $stdin, $timeout )` returns the decoded reply
	 * array or a WP_Error, and returns null for a tool it does not handle. `$cli` is `codex` or `claude`;
	 * `$sub` is one of `status`, `login-start`, `login-status`, `login-cancel`, `logout`, `models`, `ask`.
	 * Codex requests fall back to `acemedia_ai_codex_runner( null, $sub, $scope, $stdin, $timeout )`.
	 */
	private function cli_run( string $cli, string $sub, string $scope, string $stdin = '', int $timeout = 60 ) {
		if ( self::ai_switched_off() ) { return new \WP_Error( 'acemedia_ai_switched_off', 'AI features are switched off for this site in WordPress.' ); }
		if ( ! $this->cli_available( $cli ) ) { return new \WP_Error( 'acemedia_ai_' . $cli . '_unavailable', 'No runner for this command-line tool is registered on this site.' ); }
		$data = has_filter( 'acemedia_ai_cli_runner' ) ? apply_filters( 'acemedia_ai_cli_runner', null, $cli, $sub, $scope, $stdin, $timeout ) : null;
		if ( null === $data && 'codex' === $cli && has_filter( 'acemedia_ai_codex_runner' ) ) {
			$data = apply_filters( 'acemedia_ai_codex_runner', null, $sub, $scope, $stdin, $timeout );
		}
		if ( is_wp_error( $data ) ) { return $data; }
		if ( ! is_array( $data ) ) { return new \WP_Error( 'acemedia_ai_' . $cli . '_error', 'The command-line runner gave no usable reply.' ); }
		return $data;
	}
	private function codex_run( string $sub, string $scope, string $stdin = '', int $timeout = 60 ) {
		return $this->cli_run( 'codex', $sub, $scope, $stdin, $timeout );
	}
	/** Claude Code is signed in on the server by the site owner; this checks the runner and records the choice. */
	public function claude_connect( array $features, bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) || ( $network && ! is_multisite() ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' ); }
		$status = $this->cli_run( 'claude', 'status', $this->codex_scope( $network ), '', 30 );
		if ( is_wp_error( $status ) ) { return $status; }
		if ( empty( $status['connected'] ) ) { return new \WP_Error( 'acemedia_ai_claude_signed_out', 'Claude Code on this server is not signed in. Sign it in as the runner user, then save again.' ); }
		$option = $this->record_option( $network );
		$old = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
		$old = is_array( $old ) ? $old : array();
		$record = array( 'mode' => 'own', 'provider' => 'claude', 'features' => array( 'text' ), 'secret' => '', 'model' => '', 'account_label' => sanitize_text_field( (string) ( $status['account'] ?? 'Claude Code' ) ), 'updated_at' => time() );
		$carried = 'api_key' === ( $old['provider'] ?? '' ) ? ( $old['secret'] ?? '' ) : ( $old['api_secret'] ?? '' );
		if ( is_string( $carried ) && '' !== $carried ) {
			$record['api_secret'] = $carried;
			$record['features']   = self::subscription_features( $features );
		}
		if ( $network ) { update_network_option( get_current_network_id(), $option, $record ); } else { update_option( $option, $record, false ); }
		return true;
	}
	/** True when WordPress has an AI provider ready for text (Settings > Connectors) and AI is not switched off. */
	public static function wordpress_ready(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || self::ai_switched_off() ) { return false; }
		try { return true === wp_ai_client_prompt()->is_supported_for_text_generation(); } catch ( \Throwable $error ) { return false; }
	}
	public function codex_login_start( bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) || ( $network && ! is_multisite() ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' ); }
		$option = $this->record_option( $network );
		$record = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
		if ( 'wordpress' === ( $record['provider'] ?? '' ) ) { return new \WP_Error( 'acemedia_ai_explicit_connection', 'Select this scope’s own connection and save before signing in with ChatGPT.' ); }
		$status = $this->codex_run( 'login-start', $this->codex_scope( $network ), '', 75 );
		if ( ! is_wp_error( $status ) && 'disabled' === ( $record['mode'] ?? '' ) && ( ! empty( $status['pending'] ) || ! empty( $status['connected'] ) ) ) {
			// An explicit sign-in authorises reconnecting; a status poll alone never does.
			$record['mode'] = 'own';
			if ( $network ) { update_network_option( get_current_network_id(), $option, $record ); } else { update_option( $option, $record, false ); }
		}
		return is_wp_error( $status ) ? $status : $this->codex_adopt( $status, $network );
	}
	public function codex_login_cancel( bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' ); }
		return $this->codex_run( 'login-cancel', $this->codex_scope( $network ) );
	}
	/** Current bridge state; once the device code is approved the scope record is written here, so polling completes the sign-in. */
	public function codex_login_status( bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot view this connection.' ); }
		$status = $this->codex_run( 'login-status', $this->codex_scope( $network ), '', 30 );
		return is_wp_error( $status ) ? $status : $this->codex_adopt( $status, $network );
	}
	private function codex_adopt( array $status, bool $network ): array {
		$option = $this->record_option( $network );
		$record = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
		$record = is_array( $record ) ? $record : array();
		if ( 'wordpress' === ( $record['provider'] ?? '' ) || 'disabled' === ( $record['mode'] ?? '' ) ) {
			return array( 'connected' => false, 'pending' => false, 'saved' => false, 'error' => 'The saved connection choice prevents adopting this ChatGPT session.' );
		}
		if ( ! empty( $status['connected'] ) && 'codex' !== ( $record['provider'] ?? '' ) ) {
			$previous = $record;
			$record   = array( 'mode' => 'own', 'provider' => 'codex', 'features' => array( 'text' ), 'secret' => '', 'model' => '', 'updated_at' => time() );
			// Carry an existing API key (or one kept from a previous sign-in) over so images and voice keep working.
			$carried = 'api_key' === ( $previous['provider'] ?? '' ) ? ( $previous['secret'] ?? '' ) : ( $previous['api_secret'] ?? '' );
			if ( is_string( $carried ) && '' !== $carried ) {
				$record['api_secret'] = $carried;
				$record['features']   = self::subscription_features( is_array( $previous['features'] ?? null ) ? $previous['features'] : array() );
			}
			if ( $network ) { update_network_option( get_current_network_id(), $option, $record ); } else { update_option( $option, $record, false ); }
		}
		if ( ! empty( $status['connected'] ) ) {
			$label = trim( (string) ( $status['account'] ?? '' ) ) ?: 'ChatGPT account';
			$label .= ! empty( $status['plan'] ) ? ' (' . $status['plan'] . ')' : '';
			if ( ( $record['account_label'] ?? '' ) !== $label && 'codex' === ( $record['provider'] ?? '' ) ) {
				$record['account_label'] = $label;
				if ( $network ) { update_network_option( get_current_network_id(), $option, $record ); } else { update_option( $option, $record, false ); }
			}
		}
		$status['saved'] = 'codex' === ( $record['provider'] ?? '' );
		return $status;
	}
	private function codex_selected_scope(): string {
		$r = $this->resolve();
		return 'network' === ( $r['scope'] ?? '' ) ? 'network-' . (int) get_site( get_current_blog_id() )->network_id : 'site-' . (int) get_current_blog_id();
	}
	public function host_id(): string {
		$key = 'acemedia_ai_host_id_v1';
		$network = is_multisite();
		$id = $network ? get_network_option( get_current_network_id(), $key, '' ) : get_option( $key, '' );
		if ( ! $id ) {
			$candidate = 'urn:uuid:' . wp_generate_uuid4();
			if ( $network ) { add_network_option( get_current_network_id(), $key, $candidate ); } else { add_option( $key, $candidate, '', false ); }
			$id = $network ? get_network_option( get_current_network_id(), $key, '' ) : get_option( $key, '' );
		}
		return (string) $id;
	}
	/**
	 * Reduce a decoded credential file to the fields this library uses. Anything else in the file is dropped.
	 * Descriptive fields must already be plain single-line text and are passed through sanitize_text_field();
	 * the three tokens are opaque secrets, so they are checked for shape and kept byte for byte.
	 *
	 * @param mixed $raw Decoded JSON.
	 * @return array|\WP_Error
	 */
	public static function clean_import( $raw ) {
		$invalid = new \WP_Error( 'acemedia_ai_import_invalid', 'The protected credential file is incomplete.' );
		if ( ! is_array( $raw ) ) { return $invalid; }
		$clean = array();
		foreach ( array( 'id_token', 'access_token', 'refresh_token' ) as $field ) {
			$value = $raw[ $field ] ?? null;
			if ( ! is_string( $value ) || 1 !== preg_match( '/\A[\x21-\x7E]{1,16384}\z/', $value ) ) { return $invalid; }
			$clean[ $field ] = $value;
		}
		foreach ( array( 'client_id', 'validated_nonce', 'subject', 'token_type', 'ext_agent_host_id' ) as $field ) {
			$value = $raw[ $field ] ?? null;
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 512 || sanitize_text_field( $value ) !== $value ) { return $invalid; }
			$clean[ $field ] = sanitize_text_field( $value );
		}
		$expires = $raw['expires_at'] ?? null;
		// A whole number of seconds, after 1970 and before 2100; nothing is rounded or made positive.
		if ( ! is_array( $raw['scopes'] ?? null ) || ! ( is_int( $expires ) || ( is_string( $expires ) && ctype_digit( $expires ) && strlen( $expires ) <= 10 ) ) || (int) $expires <= 0 || (int) $expires > 4102444800 ) { return $invalid; }
		$clean['scopes'] = array();
		foreach ( $raw['scopes'] as $scope ) {
			// A scope that sanitising would change is refused rather than rewritten.
			if ( ! is_string( $scope ) || '' === $scope || strlen( $scope ) > 512 || sanitize_text_field( $scope ) !== $scope ) { return $invalid; }
			$clean['scopes'][] = sanitize_text_field( $scope );
		}
		$clean['scopes'] = array_values( array_unique( $clean['scopes'] ) );
		$clean['expires_at'] = absint( $expires );
		return $clean;
	}
	public function import_subscription( array $tokens, bool $network = false ) {
		$tokens = self::clean_import( $tokens );
		if ( is_wp_error( $tokens ) ) { return $tokens; }
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) || ( $network && ! is_multisite() ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' ); }
		foreach ( array( 'id_token', 'client_id', 'validated_nonce', 'subject', 'token_type' ) as $field ) { if ( ! is_string( $tokens[$field] ?? null ) || '' === $tokens[$field] ) { return new \WP_Error( 'acemedia_ai_import_invalid', 'The protected credential file is incomplete.' ); } }
		if ( $this->host_id() !== ( $tokens['ext_agent_host_id'] ?? '' ) || ! is_array( $tokens['scopes'] ?? null ) || ! in_array( 'chatgpt.tokens.use.direct', $tokens['scopes'], true ) || ! is_string( $tokens['access_token'] ?? null ) || ! is_string( $tokens['refresh_token'] ?? null ) || empty( $tokens['access_token'] ) || empty( $tokens['refresh_token'] ) || (int) ( $tokens['expires_at'] ?? 0 ) <= time() || 'bearer' !== strtolower( $tokens['token_type'] ?? '' ) ) { return new \WP_Error( 'acemedia_ai_import_invalid', 'Use a fresh credential file created for this host with ChatGPT plan permission.' ); }
		$j = wp_remote_get( 'https://auth.openai.com/.well-known/jwks.json', array( 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 131072 ) );
		if ( is_wp_error( $j ) || 200 !== wp_remote_retrieve_response_code( $j ) ) { return new \WP_Error( 'acemedia_ai_identity_unavailable', 'OpenAI identity verification is unavailable. Try importing again shortly.' ); }
		$claims = OAuth::validate( (string) ( $tokens['id_token'] ?? '' ), (string) ( $tokens['client_id'] ?? '' ), (string) ( $tokens['validated_nonce'] ?? '' ), json_decode( wp_remote_retrieve_body( $j ), true ) ?: array(), time(), (string) ( $tokens['subject'] ?? '' ) );
		if ( is_wp_error( $claims ) ) { return $claims; }
		$secret = $this->encrypt( wp_json_encode( $tokens ) );
		if ( is_wp_error( $secret ) ) { return $secret; }
		$record = array( 'mode' => 'own', 'provider' => 'chatgpt', 'features' => array( 'text' ), 'secret' => $secret, 'account_label' => sanitize_text_field( (string) ( $claims['email'] ?? 'ChatGPT account' ) ), 'updated_at' => time() );
		$option = $this->record_option( $network );
		if ( $network ) { update_network_option( get_current_network_id(), $option, $record ); } else { update_option( $option, $record, false ); }
		return true;
	}
	/** Return the available account-specific model catalogue without exposing its token. */
	public function subscription_models() {
		$r = $this->resolve();
		if ( 'wordpress' === ( $r['record']['provider'] ?? '' ) ) {
			if ( ! function_exists( 'wp_ai_client_prompt' ) || ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) ) {
				return new \WP_Error( 'acemedia_ai_wordpress_unavailable', 'The WordPress AI Client is unavailable or disabled.' );
			}
			try {
				if ( true !== wp_ai_client_prompt()->is_supported_for_text_generation() ) {
					return new \WP_Error( 'acemedia_ai_wordpress_unconfigured', 'Configure a text provider in WordPress AI settings.' );
				}
				return array( array( 'id' => 'wordpress', 'label' => 'WordPress configured text model' ) );
			} catch ( \Throwable $error ) {
				return new \WP_Error( 'acemedia_ai_wordpress_failed', 'The WordPress AI provider could not be checked.' );
			}
		}
		if ( in_array( $r['record']['provider'] ?? '', self::CLIS, true ) ) {
			$models = $this->cli_run( $r['record']['provider'], 'models', $this->codex_selected_scope(), '', 30 );
			if ( is_wp_error( $models ) ) { return $models; }
			$list = array();
			foreach ( $models as $m ) { if ( is_array( $m ) && is_string( $m['id'] ?? null ) ) { $list[] = array( 'id' => $m['id'], 'label' => (string) ( $m['label'] ?? $m['id'] ) ); } }
			return $list;
		}
		$token = $this->subscription_token(); if ( is_wp_error( $token ) ) { return $token; }
		$r = wp_remote_get( 'https://api.openai.com/v1/models', array( 'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 524288, 'headers' => array( 'Authorization' => 'Bearer ' . $token ) ) );
		if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) { return new \WP_Error( 'acemedia_ai_models_failed', 'This ChatGPT account’s models could not be loaded.' ); }
		$data = json_decode( wp_remote_retrieve_body( $r ), true ); $models = array();
		foreach ( $data['models'] ?? array() as $model ) { if ( 'list' === ( $model['visibility'] ?? '' ) && is_string( $model['slug'] ?? null ) ) { $models[] = array( 'id' => $model['slug'], 'label' => $model['display_name'] ?? $model['slug'] ); } }
		return $models;
	}
	public function subscription_text( array $messages, string $model = '' ) {
		$resolved = $this->resolve();
		if ( self::ai_switched_off() ) { return new \WP_Error( 'acemedia_ai_switched_off', 'AI features are switched off for this site in WordPress.' ); }
		if ( ! $this->subscription_selected() ) { return new \WP_Error( 'acemedia_ai_not_connected', 'Select an AI text connection first.' ); }
		if ( 'wordpress' === ( $resolved['record']['provider'] ?? '' ) ) {
			return $this->wordpress_text( $messages );
		}
		$model = (string) ( $resolved['record']['model'] ?? '' );
		if ( in_array( $resolved['record']['provider'] ?? '', self::CLIS, true ) ) {
			$answer = $this->cli_run( $resolved['record']['provider'], 'ask', $this->codex_selected_scope(), (string) json_encode( array( 'model' => $model, 'effort' => 'low', 'messages' => array_values( $messages ) ) ), 180 );
			if ( is_wp_error( $answer ) ) { return $answer; }
			if ( ! is_string( $answer['message'] ?? null ) || '' === $answer['message'] ) { return new \WP_Error( 'acemedia_ai_response_failed', 'The command-line tool returned no answer.' ); }
			return array( 'message' => $answer['message'], 'usage' => is_array( $answer['usage'] ?? null ) ? $answer['usage'] : array(), 'model' => (string) ( $answer['model'] ?? $model ) );
		}
		if ( '' === $model ) { return new \WP_Error( 'acemedia_ai_model_required', 'Choose a model from the connected ChatGPT account in Ace AI settings.' ); }
		$token = $this->subscription_token(); if ( is_wp_error( $token ) ) { return $token; }
		$answer = Responses::request( $token, $model, $messages );
		if ( ! is_wp_error( $answer ) ) { $answer['model'] = $model; }
		return $answer;
	}
	/** Core owns provider/model selection; never retry through a separately billed account. */
	public function wordpress_text( array $messages ) {
		$resolved = $this->resolve();
		if ( 'configured' !== $resolved['status'] || 'wordpress' !== ( $resolved['record']['provider'] ?? '' ) || ! in_array( 'text', $resolved['record']['features'] ?? array(), true ) ) {
			return new \WP_Error( 'acemedia_ai_feature_disabled', 'Enable text for the WordPress AI connection first.' );
		}
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) ) {
			return new \WP_Error( 'acemedia_ai_wordpress_unavailable', 'The WordPress AI Client is unavailable or disabled. No fallback was used.' );
		}
		try {
			$core_messages = array();
			$instructions = array();
			foreach ( $messages as $message ) {
				if ( ! is_array( $message ) || ! is_string( $message['content'] ?? null ) ) {
					return new \WP_Error( 'acemedia_ai_invalid_prompt', 'The text prompt is invalid.' );
				}
				$role = $message['role'] ?? 'user';
				if ( 'system' === $role ) { $instructions[] = $message['content']; continue; }
				if ( ! in_array( $role, array( 'user', 'assistant' ), true ) ) {
					return new \WP_Error( 'acemedia_ai_invalid_prompt', 'The text prompt role is invalid.' );
				}
				$core_messages[] = array( 'role' => 'assistant' === $role ? 'model' : 'user', 'parts' => array( array( 'type' => 'text', 'text' => $message['content'] ) ) );
			}
			if ( ! $core_messages ) { return new \WP_Error( 'acemedia_ai_invalid_prompt', 'The text prompt is empty.' ); }
			$prompt = wp_ai_client_prompt( $core_messages );
			if ( $instructions ) { $prompt = $prompt->using_system_instruction( implode( "\n\n", $instructions ) ); }
			if ( true !== $prompt->is_supported_for_text_generation() ) {
				return new \WP_Error( 'acemedia_ai_wordpress_unconfigured', 'Configure a text provider in WordPress AI settings. No fallback was used.' );
			}
			$text = $prompt->generate_text();
			if ( is_wp_error( $text ) ) { return $text; }
			if ( ! is_string( $text ) || '' === trim( $text ) ) {
				return new \WP_Error( 'acemedia_ai_response_failed', 'The WordPress AI provider returned no text.' );
			}
			return array( 'message' => $text, 'usage' => array(), 'model' => 'wordpress' );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'acemedia_ai_wordpress_failed', 'The WordPress AI request failed. Check the configured provider. No fallback was used.' );
		}
	}

	public function save_subscription_model( string $model, bool $network = false ) {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) { return new \WP_Error( 'acemedia_ai_forbidden', 'You cannot change this connection.' ); }
		$option = $this->record_option( $network );
		$r = $network ? get_network_option( get_current_network_id(), $option, array() ) : get_option( $option, array() );
		if ( ! in_array( $r['provider'] ?? '', self::SUBSCRIPTIONS, true ) ) { return new \WP_Error( 'acemedia_ai_no_own_subscription', 'Connect a signed-in text account at this scope first.' ); }
		$models = ( $network ? new self( true ) : $this )->subscription_models(); if ( is_wp_error( $models ) ) { return $models; }
		if ( ( '' !== $model || ! in_array( $r['provider'], self::CLIS, true ) ) && ! in_array( $model, array_column( $models, 'id' ), true ) ) { return new \WP_Error( 'acemedia_ai_model_unavailable', 'Choose a model available to this account.' ); }
		$r['model'] = $model;
		if ( $network ) { update_network_option( get_current_network_id(), $option, $r ); } else { update_option( $option, $r, false ); }
		return true;
	}
	private function subscription_token() {
		global $wpdb;
		$resolved = $this->resolve();
		if ( 'configured' !== $resolved['status'] || 'chatgpt' !== ( $resolved['record']['provider'] ?? '' ) ) { return new \WP_Error( 'acemedia_ai_not_connected', 'The ChatGPT connection is unavailable. No fallback was used.' ); }
		$network = 'network' === $resolved['scope'];
		$id = $network ? (int) get_site( get_current_blog_id() )->network_id : get_current_blog_id();
		$table = $network ? $wpdb->sitemeta : $wpdb->options;
		$option = $this->record_option( $network, $id );
		$where = $network ? array( 'site_id' => $id, 'meta_key' => $option ) : array( 'option_name' => $option );
		$column = $network ? 'meta_value' : 'option_value';
		$load = function () use ( $wpdb, $network, $id, $table, $column, $option ) {
			$sql = $network ? $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE site_id=%d AND meta_key=%s LIMIT 1", $id, $option ) : $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name=%s LIMIT 1", $option );
			$record = maybe_unserialize( $wpdb->get_var( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above.
			if ( ! is_array( $record ) || 'own' !== ( $record['mode'] ?? '' ) || 'chatgpt' !== ( $record['provider'] ?? '' ) ) { return new \WP_Error( 'acemedia_ai_connection_changed', 'The connection changed.' ); }
			$plain = $this->decrypt( $record['secret'] );
			return is_wp_error( $plain ) ? $plain : json_decode( $plain, true );
		};
		$cas = function ( $old, $next ) use ( $wpdb, $table, $column, $where, $network, $id, $option ) {
			$sql = $network ? $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE site_id=%d AND meta_key=%s LIMIT 1", $id, $option ) : $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name=%s LIMIT 1", $option );
			$raw = $wpdb->get_var( $sql ); $record = maybe_unserialize( $raw ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above.
			if ( ! is_array( $record ) || 'chatgpt' !== ( $record['provider'] ?? '' ) ) { return false; }
			$plain = $this->decrypt( $record['secret'] ); if ( is_wp_error( $plain ) || json_decode( $plain, true ) !== $old ) { return false; }
			$secret = $this->encrypt( wp_json_encode( $next ) ); if ( is_wp_error( $secret ) ) { return false; }
			$record['secret'] = $secret;
			$updated = $wpdb->update( $table, array( $column => maybe_serialize( $record ) ), $where + array( $column => $raw ) );
			if ( $network ) { wp_cache_delete( $id . ':' . $option, 'site-options' ); } else { wp_cache_delete( $option, 'options' ); }
			return 1 === $updated;
		};
		$lock_name = 'acemedia_ai_refresh_' . ( $network ? 'network_' : 'site_' ) . $id;
		$locks = $wpdb->base_prefix . 'options';
		$lock = static function () use ( $wpdb, $locks, $lock_name ) {
			$owner = ( time() + 120 ) . ':' . bin2hex( random_bytes( 16 ) );
			// Expiry is checked here and the stale lock removed by its exact value, so this runs the same on MySQL and SQLite.
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$locks} WHERE option_name=%s", $lock_name ) );
			if ( is_string( $held ) && (int) $held < time() ) { $wpdb->query( $wpdb->prepare( "DELETE FROM {$locks} WHERE option_name=%s AND option_value=%s", $lock_name, $held ) ); }
			return 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$locks} (option_name, option_value, autoload) VALUES (%s,%s,'no')", $lock_name, $owner ) ) ? $owner : false;
		};
		$unlock = static function ( $owner ) use ( $wpdb, $locks, $lock_name ) { $wpdb->query( $wpdb->prepare( "DELETE FROM {$locks} WHERE option_name=%s AND option_value=%s", $lock_name, $owner ) ); };
		$refresh = static function ( $tokens ) {
			$r = wp_remote_post( 'https://auth.openai.com/api/accounts/oauth/token', array( 'timeout' => 30, 'redirection' => 0, 'limit_response_size' => 131072, 'body' => array( 'grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token'], 'resource' => 'https://api.openai.com/v1' ) ) );
			if ( is_wp_error( $r ) ) { return new \WP_Error( 'acemedia_ai_refresh_failed', 'The ChatGPT session could not be refreshed. Try again shortly.' ); }
			$data = json_decode( wp_remote_retrieve_body( $r ), true );
			return is_array( $data ) ? $data : new \WP_Error( 'acemedia_ai_refresh_failed', 'ChatGPT returned an invalid refresh response.' );
		};
		return Session::access( $load, $cas, $lock, $unlock, $refresh, time() );
	}

	/** Authenticated encryption; moving DB without its WordPress salts requires reconnecting. */
	private function encrypt( string $secret ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return new \WP_Error( 'acemedia_ai_encryption_unavailable', 'OpenSSL is required to save the connection.' );
		}
		$iv = random_bytes( 12 );
		$tag = '';
		$cipher = openssl_encrypt( $secret, 'aes-256-gcm', hash( 'sha256', wp_salt( 'auth' ), true ), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher ) { return new \WP_Error( 'acemedia_ai_encrypt_failed', 'The connection could not be protected.' ); }
		return base64_encode( $iv . $tag . $cipher );
	}

	private function decrypt( string $stored ) {
		$raw = base64_decode( $stored, true );
		if ( ! function_exists( 'openssl_decrypt' ) || false === $raw || strlen( $raw ) < 29 ) {
			return new \WP_Error( 'acemedia_ai_secret_unavailable', 'Reconnect the shared AI account.' );
		}
		$value = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', hash( 'sha256', wp_salt( 'auth' ), true ), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $value ? new \WP_Error( 'acemedia_ai_secret_unavailable', 'Reconnect the shared AI account.' ) : $value;
	}
}
