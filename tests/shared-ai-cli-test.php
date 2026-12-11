<?php
/** Standalone tests for the generic command-line runner (Codex CLI and Claude Code) and the site-wide AI switch. No programs run. */
$GLOBALS['ace_filters'] = array();
function add_filter( $tag, $cb, $priority = 10, $args = 1 ) { $GLOBALS['ace_filters'][ $tag ][] = $cb; return true; }
function has_filter( $tag ) { return ! empty( $GLOBALS['ace_filters'][ $tag ] ); }
function apply_filters( $tag, $value, ...$args ) { foreach ( $GLOBALS['ace_filters'][ $tag ] ?? array() as $cb ) { $value = $cb( $value, ...$args ); } return $value; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
$GLOBALS['ai_on'] = true;
function wp_supports_ai() { return $GLOBALS['ai_on']; }
require __DIR__ . '/shared-ai-connection-test.php';
use AceMedia\SharedAI\V1\Service;

$GLOBALS['site_records'] = array(); $GLOBALS['network_records'] = array(); $GLOBALS['blog'] = 3; $GLOBALS['multisite'] = false;
$GLOBALS['caps'] = array( 'manage_options' => true );
$s = new Service();
$calls = array();

check( ! $s->cli_available( 'claude' ) && ! $s->cli_available( 'codex' ), 'No runner means no command-line tool' );
check( 'acemedia_ai_claude_unavailable' === $s->save( 'claude', '', array( 'text' ) )->code, 'Claude Code cannot be chosen without a runner' );

// A runner that only handles Claude Code; Codex stays on the older dedicated filter.
add_filter( 'acemedia_ai_cli_runner', function ( $reply, $cli, $sub, $scope, $stdin = '', $timeout = 60 ) use ( &$calls ) {
	if ( null !== $reply || 'claude' !== $cli ) { return $reply; }
	$calls[] = "$cli $sub $scope";
	if ( 'status' === $sub ) { return array( 'connected' => ! empty( $GLOBALS['claude_signed_in'] ), 'account' => 'Claude Max' ); }
	if ( 'models' === $sub ) { return array( array( 'id' => 'sonnet', 'label' => 'Sonnet' ) ); }
	if ( 'ask' === $sub ) { $GLOBALS['claude_stdin'] = $stdin; return array( 'message' => 'Claude answer', 'model' => 'sonnet', 'usage' => array() ); }
	if ( 'logout' === $sub ) { return array( 'connected' => false ); }
	return new WP_Error( 'bad', 'bad' );
}, 10, 6 );
add_filter( 'acemedia_ai_codex_runner', function ( $reply, $sub ) { return 'models' === $sub ? array( array( 'id' => 'gpt', 'label' => 'GPT' ) ) : array( 'connected' => false ); }, 10, 5 );

check( $s->cli_available( 'claude' ) && $s->cli_available( 'codex' ), 'Generic runner and legacy Codex runner are both detected' );
check( ! $s->cli_available( 'bash' ), 'Only known tools are accepted' );
$GLOBALS['claude_signed_in'] = false;
check( 'acemedia_ai_claude_signed_out' === $s->save( 'claude', '', array( 'text' ) )->code, 'A signed-out Claude Code is refused' );
$GLOBALS['claude_signed_in'] = true;
check( true === $s->save( 'claude', '', array( 'text' ) ), 'A signed-in Claude Code is saved' );
$st = $s->status();
check( 'configured' === $st['status'] && 'claude' === $st['provider'] && 'Claude Max' === $st['account_label'], 'Claude Code resolves as the configured provider' );
check( in_array( 'claude status site-3', $calls, true ), 'Requests carry the site scope' );
$answer = $s->subscription_text( array( array( 'role' => 'user', 'content' => 'Hello' ) ) );
check( is_array( $answer ) && 'Claude answer' === $answer['message'], 'Text goes through the Claude Code runner' );
check( false !== strpos( (string) $GLOBALS['claude_stdin'], '"Hello"' ), 'The prompt reaches the runner on standard input' );
check( array( array( 'id' => 'sonnet', 'label' => 'Sonnet' ) ) === $s->subscription_models(), 'Claude Code lists its models through the runner' );
check( 'acemedia_ai_subscription_transport' === $s->api_key( 'text' )->code, 'Text is never sent through an API key while Claude Code is selected' );
check( 'acemedia_ai_feature_disabled' === $s->api_key( 'images' )->code, 'Images stay off unless an API key is added and ticked' );
$record = get_option( Service::OPTION );
check( '' === $record['secret'] && ! isset( $record['api_secret'] ), 'Nothing secret is stored for Claude Code' );

// The site owner's WordPress-wide AI switch turns every provider off.
$GLOBALS['ai_on'] = false;
check( 'switched_off' === $s->status()['status'], 'Status reports AI switched off' );
check( 'acemedia_ai_switched_off' === $s->subscription_text( array( array( 'role' => 'user', 'content' => 'x' ) ) )->code, 'No text request while AI is switched off' );
check( 'acemedia_ai_switched_off' === $s->api_key( 'images', 'legacy-key' )->code, 'Even a legacy plugin key is withheld while AI is switched off' );
$before = count( $calls );
$s->subscription_text( array( array( 'role' => 'user', 'content' => 'x' ) ) );
check( count( $calls ) === $before, 'The runner is not called while AI is switched off' );
$GLOBALS['ai_on'] = true;

$s->disconnect_subscription();
check( 'disabled' === get_option( Service::OPTION )['mode'], 'Disconnecting switches this scope off' );
check( in_array( 'claude logout site-3', $calls, true ), 'Disconnecting Claude Code signs the runner out' );
echo "$count command-line runner checks passed\n";
