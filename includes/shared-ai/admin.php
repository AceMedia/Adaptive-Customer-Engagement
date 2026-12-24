<?php
namespace AceMedia\SharedAI\V1;
defined( 'ABSPATH' ) || exit;
final class Admin {
	public static function register() {
		add_action( 'admin_menu', static function () {
			add_options_page( 'Ace AI connection', 'Ace AI connection', 'manage_options', 'acemedia-ai-connection', array( __CLASS__, 'render' ) );
		} );
		add_action( 'network_admin_menu', static function () {
			add_submenu_page( 'settings.php', 'Ace AI connection', 'Ace AI connection', 'manage_network_options', 'acemedia-ai-connection', array( __CLASS__, 'render' ) );
		} );
		add_action( 'wp_ajax_acemedia_ai_codex_status', array( __CLASS__, 'ajax_codex_status' ) );
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'ability_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ) );
	}
	/** Abilities API (WordPress 6.9+): a read-only view of the connection, never any secret. */
	public static function ability_category() {
		if ( function_exists( 'wp_register_ability_category' ) && ! ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'acemedia-ai' ) ) ) {
			wp_register_ability_category( 'acemedia-ai', array( 'label' => 'Ace AI connection', 'description' => 'The shared AI connection used by Ace plugins.' ) );
		}
	}
	public static function abilities() {
		if ( ! function_exists( 'wp_register_ability' ) || ( function_exists( 'wp_has_ability' ) && wp_has_ability( 'acemedia-ai/connection-status' ) ) ) { return; }
		wp_register_ability( 'acemedia-ai/connection-status', array(
			'label'               => 'Ace AI connection status',
			'description'         => 'Which AI connection Ace plugins use on this site and whether it is ready. Returns no keys or tokens.',
			'category'            => 'acemedia-ai',
			'input_schema'        => array( 'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false ),
			'output_schema'       => array( 'type' => 'object', 'properties' => array(
				'status'          => array( 'type' => 'string' ),
				'scope'           => array( 'type' => 'string' ),
				'provider'        => array( 'type' => 'string' ),
				'wordpress_ready' => array( 'type' => 'boolean' ),
				'cli_runners'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			) ),
			'execute_callback'    => static function () {
				$service = acemedia_ai_connection_service();
				$status = $service ? $service->status() : array( 'status' => 'unavailable', 'scope' => 'site', 'provider' => '' );
				$runners = array();
				foreach ( Service::CLIS as $cli ) { if ( $service && $service->cli_available( $cli ) ) { $runners[] = $cli; } }
				return array( 'status' => (string) $status['status'], 'scope' => (string) $status['scope'], 'provider' => (string) ( $status['provider'] ?? '' ), 'wordpress_ready' => Service::wordpress_ready(), 'cli_runners' => $runners );
			},
			'permission_callback' => static function () { return current_user_can( 'manage_options' ); },
			'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ), 'show_in_rest' => true ),
		) );
	}
	/** Steps and an example runner for Codex CLI or Claude Code. The library itself never runs programs. */
	private static function cli_section( Service $service ) {
		$codex = $service->cli_available( 'codex' );
		$claude = $service->cli_available( 'claude' );
		?><h2>Command-line AI on this server</h2>
		<p>Codex CLI and Claude Code can power text here through your own subscription, signed in on this server. Runner status: Codex CLI <strong><?php echo esc_html( $codex ? 'ready' : 'not set up' ); ?></strong>, Claude Code <strong><?php echo esc_html( $claude ? 'ready' : 'not set up' ); ?></strong>.</p>
		<details><summary>How to connect Codex CLI or Claude Code</summary>
		<p>This plugin never runs programs itself. You add a small runner on your own server that calls the tool, and the plugin sends it requests through the <code>acemedia_ai_cli_runner</code> filter. Nothing from your account is stored in the plugin or sent anywhere except to the tool you choose.</p>
		<ol>
		<li>On the server, create a dedicated system user for the AI tool (not the web server user, and never root).</li>
		<li>Install the tool for that user: Codex CLI (<code>npm install -g @openai/codex</code>) or Claude Code (<code>npm install -g @anthropic-ai/claude-code</code>).</li>
		<li>Sign in as that user: <code>codex login</code> for Codex, or <code>claude</code> then <code>/login</code> for Claude Code. Keep one home folder per site or network so accounts never mix.</li>
		<li>Allow the web server user to run one fixed wrapper script as that user, and nothing else (for example a single <code>sudoers</code> line naming the script).</li>
		<li>Add a must-use plugin that hooks <code>acemedia_ai_cli_runner</code> and calls the wrapper, as below. Return <code>null</code> for any tool you do not handle.</li>
		<li>Choose the tool here: Codex through "Sign in with ChatGPT" above, or Claude Code from the connection list below.</li>
		</ol>
		<pre style="white-space:pre-wrap;max-width:60em"><?php echo esc_html( self::runner_example() ); ?></pre>
		<p>The wrapper reads the request from standard input and prints one JSON object: <code>status</code> and <code>login-status</code> return <code>connected</code>, <code>pending</code>, <code>account</code>; <code>ask</code> receives <code>{"model","messages"}</code> and returns <code>message</code>, <code>model</code>, <code>usage</code>; <code>models</code> returns a list of <code>{"id","label"}</code>. Codex non-interactive mode is <code>codex exec</code>; Claude Code's is <code>claude -p</code>.</p>
		</details><?php
	}
	private static function runner_example(): string {
		return "<?php\n// wp-content/mu-plugins/ai-cli-runner.php\nadd_filter( 'acemedia_ai_cli_runner', function ( \$reply, \$cli, \$sub, \$scope, \$stdin, \$timeout ) {\n\tif ( null !== \$reply || ! in_array( \$cli, array( 'codex', 'claude' ), true ) ) {\n\t\treturn \$reply;\n\t}\n\t// One fixed wrapper, run as the AI tool's own user. Arguments are fixed words; the request goes on standard input.\n\t\$command = array( 'sudo', '-n', '-u', 'ai-runner', '/usr/local/bin/ai-cli-wrapper', \$cli, \$sub, \$scope );\n\t\$process = proc_open( \$command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), \$pipes );\n\tif ( ! is_resource( \$process ) ) {\n\t\treturn new WP_Error( 'ai_runner_failed', 'The AI runner could not start.' );\n\t}\n\tfwrite( \$pipes[0], \$stdin );\n\tfclose( \$pipes[0] );\n\t\$out = stream_get_contents( \$pipes[1] );\n\tproc_close( \$process );\n\t\$data = json_decode( (string) \$out, true );\n\treturn is_array( \$data ) ? \$data : new WP_Error( 'ai_runner_failed', 'The AI runner gave no usable reply.' );\n}, 10, 6 );\n";
	}
	/** Polled by the sign-in screen until the device code is approved; the service saves the record itself. */
	public static function ajax_codex_status() {
		$network = isset( $_GET['network'] ) && is_string( $_GET['network'] ) && 1 === absint( wp_unslash( $_GET['network'] ) );
		check_ajax_referer( 'acemedia-ai-codex-status-' . ( $network ? 'network' : 'site' ) );
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) { wp_send_json_error( array( 'message' => 'Forbidden' ), 403 ); }
		$service = $network ? new Service( true ) : acemedia_ai_connection_service();
		$status = $service->codex_login_status( $network );
		if ( is_wp_error( $status ) ) { wp_send_json_error( array( 'message' => $status->get_error_message() ) ); }
		wp_send_json_success( $status );
	}
	private static function codex_section( Service $service, bool $network, array $record ) {
		if ( 'wordpress' === ( $record['provider'] ?? '' ) ) {
			?><p>WordPress AI is selected. To use ChatGPT instead, select this scope’s own connection and save before signing in.</p><?php
			return;
		}
		if ( ! $service->codex_available() ) {
			?><h2>Sign in with ChatGPT</h2><p>Signing in from this screen needs a Codex runner supplied by your host through the <code>acemedia_ai_codex_runner</code> filter. See <code>docs/SHARED-AI-CONNECTION.md</code>.</p><?php
			return;
		}
		$status = $service->codex_login_status( $network );
		?><h2>Sign in with ChatGPT</h2><?php
		if ( is_wp_error( $status ) ) { ?><div class="notice notice-error inline"><p><?php echo esc_html( $status->get_error_message() ); ?></p></div><?php return; }
		if ( ! empty( $status['error'] ) ) { ?><div class="notice notice-warning inline"><p><?php echo esc_html( $status['error'] ); ?></p></div><?php }
		if ( ! empty( $status['connected'] ) ) {
			?><p>Connected as <strong><?php echo esc_html( $record['account_label'] ?? ( $status['account'] ?? 'ChatGPT account' ) ); ?></strong> through this server’s own Codex instance. Text features in Ace plugins now use this account’s allowance.</p>
			<form method="post"><?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?><input type="hidden" name="intent" value="disconnect"><?php submit_button( 'Sign out of ChatGPT at this scope', 'secondary' ); ?></form><?php
		} elseif ( ! empty( $status['pending'] ) && ! empty( $status['code'] ) ) {
			$url = $status['url'] ?: 'https://auth.openai.com/codex/device';
			?><ol><li>Open <a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $status['url'] ?: 'https://auth.openai.com/codex/device' ); ?></a> and sign in to the ChatGPT account whose subscription should power this <?php echo esc_html( $network ? 'network' : 'site' ); ?>.</li>
			<li>Enter this one-time code (it expires in 15 minutes):<br><code style="font-size:1.6em;letter-spacing:.08em"><?php echo esc_html( $status['code'] ); ?></code></li></ol>
			<p id="ace-ai-codex-wait">Waiting for approval… this page updates by itself once the code is accepted.</p>
			<form method="post" style="display:inline"><?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?><input type="hidden" name="intent" value="codex_cancel"><?php submit_button( 'Cancel sign-in', 'secondary', 'submit', false ); ?></form>
			<?php wp_print_inline_script_tag( '(function(){var u=' . (wp_json_encode( add_query_arg( array( 'action' => 'acemedia_ai_codex_status', 'network' => $network ? 1 : 0, '_wpnonce' => wp_create_nonce( 'acemedia-ai-codex-status-' . ( $network ? 'network' : 'site' ) ) ), admin_url( 'admin-ajax.php' ) ) )) . ';function tick(){fetch(u,{credentials:\'same-origin\'}).then(function(r){return r.json()}).then(function(j){var d=j&&j.data||{};if(d.connected){location.reload();return;}if(!d.pending){document.getElementById(\'ace-ai-codex-wait\').textContent=d.error||\'The code expired or the sign-in was cancelled. Start again.\';return;}setTimeout(tick,4000);}).catch(function(){setTimeout(tick,8000);});}setTimeout(tick,4000);})();' ); ?><?php
		} elseif ( ! empty( $status['pending'] ) ) {
			?><p id="ace-ai-codex-wait">Codex is requesting a sign-in code… <a href="">Refresh</a> in a few seconds.</p><?php
		} else {
			?><p>Sign in with the ChatGPT account whose subscription should power Ace plugins at this scope. Codex on this server shows you a one-time code; approve it in your browser and you are connected. Nothing is downloaded and no credential file is handled.</p>
			<form method="post"><?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?><input type="hidden" name="intent" value="codex_login">
			<p><label><input type="checkbox" name="authorise_scope" value="1" required> I authorise this ChatGPT connection for Ace plugins and their scheduled jobs on <?php echo esc_html( $network ? 'this network, except sites with their own override or AI switched off' : 'this site' ); ?>.</label></p>
			<?php submit_button( 'Sign in with ChatGPT', 'primary' ); ?></form><?php
		}
	}
	public static function render() {
		$network = is_network_admin();
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) { return; }
		$service = $network ? new Service( true ) : acemedia_ai_connection_service();
		$message = '';
		if ( 'post' === sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			check_admin_referer( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) );
			$mode = isset( $_POST['connection_mode'] ) && is_string( $_POST['connection_mode'] ) ? sanitize_key( wp_unslash( $_POST['connection_mode'] ) ) : '';
			$key = isset( $_POST['api_key'] ) && is_string( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
			$features = isset( $_POST['features'] ) && is_array( $_POST['features'] ) ? array_values( array_filter( map_deep( wp_unslash( $_POST['features'] ), 'sanitize_key' ), 'is_string' ) ) : array();
			$intent = isset( $_POST['intent'] ) && is_string( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : 'settings';
			if ( 'import' === $intent ) {
				// The upload is read once, as JSON, and never moved or kept. Each part of the upload entry is read and validated on its own;
				// Service::clean_import() then keeps only the known credential fields and drops everything else in the file.
				$tmp = isset( $_FILES['credential_file']['tmp_name'] ) && is_string( $_FILES['credential_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['credential_file']['tmp_name'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- PHP sets this server path and WordPress adds no slashes to $_FILES, so unslashing would corrupt a Windows path; a path the sanitiser changes fails is_uploaded_file() below and the import is refused.
				$name = isset( $_FILES['credential_file']['name'] ) && is_string( $_FILES['credential_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['credential_file']['name'] ) ) : '';
				$error = isset( $_FILES['credential_file']['error'] ) && is_numeric( $_FILES['credential_file']['error'] ) ? absint( $_FILES['credential_file']['error'] ) : -1;
				$size = isset( $_FILES['credential_file']['size'] ) && is_numeric( $_FILES['credential_file']['size'] ) ? absint( $_FILES['credential_file']['size'] ) : 0;
				$authorised = isset( $_POST['authorise_scope'] ) && is_string( $_POST['authorise_scope'] ) && '1' === sanitize_key( wp_unslash( $_POST['authorise_scope'] ) );
				$valid = $authorised && '' !== $tmp && '' !== $name && UPLOAD_ERR_OK === $error && $size > 0 && $size < 131072 && is_uploaded_file( $tmp );
				$decoded = $valid ? json_decode( (string) file_get_contents( $tmp ), true ) : null;
				$tokens = is_array( $decoded ) ? Service::clean_import( $decoded ) : new \WP_Error( 'acemedia_ai_import_invalid', 'Choose the protected credential file and confirm the intended scope.' );
				$result = is_wp_error( $tokens ) ? $tokens : $service->import_subscription( $tokens, $network );
			} elseif ( 'disconnect' === $intent ) {
				$result = $service->disconnect_subscription( $network );
			} elseif ( 'codex_login' === $intent ) {
				$result = ! ( isset( $_POST['authorise_scope'] ) && is_string( $_POST['authorise_scope'] ) && '1' === sanitize_key( wp_unslash( $_POST['authorise_scope'] ) ) ) ? new \WP_Error( 'acemedia_ai_scope_required', 'Confirm the scope this ChatGPT account should power.' ) : $service->codex_login_start( $network );
				if ( ! is_wp_error( $result ) ) { $result = ! empty( $result['connected'] ) ? true : ( ! empty( $result['code'] ) ? 'Enter the code below to finish signing in.' : ( $result['error'] ?: 'Codex is still requesting a code. Refresh in a moment.' ) ); }
			} elseif ( 'codex_cancel' === $intent ) {
				$result = $service->codex_login_cancel( $network ); $result = is_wp_error( $result ) ? $result : 'Sign-in cancelled.';
			} elseif ( 'model' === $intent ) {
				$model = isset( $_POST['subscription_model'] ) && is_string( $_POST['subscription_model'] ) ? sanitize_text_field( wp_unslash( $_POST['subscription_model'] ) ) : '';
				$result = $service->save_subscription_model( $model, $network );
			} else {
				$result = $service->save( $mode, $key, $features, $network );
			}
			$message = is_wp_error( $result ) ? $result->get_error_message() : ( is_string( $result ) ? $result : 'Connection settings saved. No inference request was made.' );
			if ( ! is_wp_error( $result ) && 'settings' === $intent && $service->subscription_key_missing( $network ) ) { $message = 'Saved. Images and voice are ticked but need an OpenAI API key alongside the ChatGPT sign-in: add one above and save again.'; }
		}
		$record = $network ? get_network_option( get_current_network_id(), Service::OPTION, array() ) : get_option( Service::OPTION, array() );
		$mode = in_array( $record['provider'] ?? '', array( 'wordpress', 'claude' ), true ) ? $record['provider'] : ( $record['mode'] ?? ( is_multisite() && ! $network ? 'inherit' : ( function_exists( 'wp_ai_client_prompt' ) ? 'wordpress' : 'own' ) ) );
		$status = $network ? Service::resolve_records( $record, null, false, time() ) : $service->status();
		if ( $network ) { $status['scope'] = 'network'; }
		$features = $record['features'] ?? array( 'text' );
		$signed_in = in_array( $record['provider'] ?? '', Service::SUBSCRIPTIONS, true );
		?>
		<div class="wrap"><h1>Ace AI connection</h1>
		<p><?php echo esc_html( $network ? 'One connection for Ace plugins across this network. Each site can use its own connection or switch AI off.' : 'One connection for the Ace plugins on this site, including their scheduled jobs.' ); ?></p>
		<?php if ( $message ) { ?><div class="notice notice-info"><p><?php echo esc_html( $message ); ?></p></div><?php } ?>
		<p><strong>Current state:</strong> <?php echo esc_html( $status['status'] . ' (' . $status['scope'] . ')' ); ?>. <?php echo esc_html( 'unmanaged' === $status['status'] ? 'Existing plugin keys remain in use until you configure a shared connection.' : 'These shared settings control Ace AI access. No old plugin key will be used as a fallback.' ); ?></p>
		<?php if ( ! empty( $status['account_label'] ) ) { ?><p>Connected account: <?php echo esc_html( $status['account_label'] ); ?>. Model: <?php echo esc_html( $status['model'] ?: ( 'codex' === $status['provider'] ? 'Codex default' : 'Choose a model' ) ); ?>.</p><?php } ?>
		<?php if ( Service::ai_switched_off() ) { ?><div class="notice notice-warning inline"><p>AI features are switched off for this site in WordPress (<code>WP_AI_SUPPORT</code> or the <code>wp_supports_ai</code> filter). Ace plugins send nothing to any AI provider until it is switched back on.</p></div><?php } ?>
		<?php if ( Service::wordpress_ready() && 'wordpress' !== ( $record['provider'] ?? '' ) ) { ?><div class="notice notice-info inline"><p>WordPress already has an AI provider set up for text under <a href="<?php echo esc_url( admin_url( 'options-general.php?page=connectors' ) ); ?>">Settings &gt; Connectors</a>. Choose "WordPress AI Client" below to use the same provider and keys here.</p></div><?php } ?>
		<?php self::codex_section( $service, $network, is_array( $record ) ? $record : array() ); ?>
		<?php self::cli_section( $service ); ?>
		<h2>Connection mode</h2>
		<?php
		// A host plugin with a save bar opts in through this filter and handles that post itself;
		// otherwise the form keeps its own Save button.
		$savebar = (bool) apply_filters( 'acemedia_ai_connection_savebar', false, $network );
		?>
		<?php if ( $savebar ) { ?><form method="post" data-ace-savebar="admin-post" data-ace-savebar-autosave="0" data-ace-savebar-reload="1"><?php } else { ?><form method="post"><?php } ?>
		<?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?>
		<p><label for="ace-ai-mode">Connection</label><br><select id="ace-ai-mode" name="connection_mode">
		<?php if ( is_multisite() && ! $network ) { ?><option value="inherit" <?php selected( $mode, 'inherit' ); ?>>Use the network connection</option><?php } ?>
		<option value="wordpress" <?php selected( $mode, 'wordpress' ); ?>>WordPress AI Client (recommended for text)</option>
		<option value="claude" <?php selected( $mode, 'claude' ); ?> <?php disabled( ! $service->cli_available( 'claude' ) ); ?>>Claude Code on this server<?php echo $service->cli_available( 'claude' ) ? '' : ' (needs a runner, see above)'; ?></option>
		<option value="own" <?php selected( $mode, 'own' ); ?>><?php echo esc_html( $network ? 'Use this network connection' : 'Use this site’s own connection' ); ?></option>
		<option value="disabled" <?php selected( $mode, 'disabled' ); ?>>Switch AI off</option></select></p>
		<p>WordPress AI uses the provider and model configured in WordPress. Save this choice and enable text to authorise selected writing prompts and content to be sent there. It requires a supported WordPress version and a configured text provider. Existing explicit connections are kept until you change them. Images and voice need a separate OpenAI connection.</p>
		<h2>Alternative: OpenAI API key</h2><p><?php echo esc_html( $signed_in ? 'Your ChatGPT sign-in provides text. Add an API key here as well to allow image generation and voice, which are separately billed, then tick them below.' : 'This is separately billed API access. It does not use a ChatGPT subscription.' ); ?></p>
		<p><label for="ace-ai-key">API key</label><br><input class="regular-text" type="password" id="ace-ai-key" name="api_key" value="" autocomplete="new-password"><br>Leave blank to keep this scope’s saved key. Keys are never shown here.</p>
		<fieldset><legend>Allow this connection to provide</legend>
		<?php foreach ( array( 'text' => 'Text suggestions', 'images' => 'Image generation', 'audio' => 'Voice and transcription' ) as $feature => $label ) { ?>
		<label style="display:block"><input type="checkbox" name="features[]" value="<?php echo esc_attr( $feature ); ?>" <?php checked( $signed_in && 'text' === $feature ? true : in_array( $feature, $features, true ) ); disabled( $signed_in && 'text' === $feature ); ?>> <?php echo esc_html( $label ); ?><?php echo $signed_in && 'text' === $feature ? ' (from the ChatGPT sign-in)' : ''; ?></label>
		<?php } ?></fieldset>
		<p>Switching off or choosing inheritance removes this scope’s stored key. It does not revoke the key at OpenAI. A missing or expired override never falls back to another account.</p>
		<?php if ( $savebar ) { ?><noscript><?php submit_button( 'Save connection settings' ); ?></noscript><?php } else { submit_button( 'Save connection settings' ); } ?></form>
		<details><summary>Alternative: import a credential file from the sign-in helper</summary>
		<p>For an open-source installation without a Codex runner, complete sign-in on the computer running your browser, then import its protected credential file here. This is a separate route from a registered commercial website callback.</p>
		<p>Host ID: <code><?php echo esc_html( $service->host_id() ); ?></code></p>
		<?php $helper = dirname( __DIR__, 2 ) . '/bin/ace-chatgpt-login.mjs'; if ( is_readable( $helper ) ) { ?><p><a class="button" download="ace-chatgpt-login.mjs" href="<?php echo esc_url( plugins_url( 'bin/ace-chatgpt-login.mjs', dirname( __DIR__, 2 ) . '/bootstrap.php' ) ); ?>">Download sign-in helper</a></p><?php } ?>
		<details><summary>Set up on a self-hosted server</summary><ol><li>Download the helper to the computer running your browser. It needs Node.js 20 or newer.</li><li>Run this command in a private folder, open the one-time link it prints, and authorise ChatGPT plan access.</li><li>Import the resulting credential file below, then choose a text model. Remove the transfer file when the import is complete.</li></ol><pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html( 'node ace-chatgpt-login.mjs ' . $service->host_id() . ' ace-chatgpt-credentials.json' ); ?></pre><p>Keep credentials private. Never paste them into chat or tickets. The companion registration file can be retained privately for later sign-in to the same account.</p></details>
		<form method="post" enctype="multipart/form-data">
		<?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?>
		<input type="hidden" name="intent" value="import">
		<p><label>Protected credential file <input type="file" name="credential_file" accept="application/json,.json" required></label></p>
		<p><label><input type="checkbox" name="authorise_scope" value="1" required> I authorise this ChatGPT connection for Ace plugins and their scheduled jobs on <?php echo esc_html( $network ? 'this network, except sites with their own override or AI switched off' : 'this site' ); ?>.</label></p>
		<?php submit_button( 'Import ChatGPT connection', 'secondary' ); ?></form></details>
		<?php if ( $service->subscription_selected() && in_array( $record['provider'] ?? '', Service::SUBSCRIPTIONS, true ) ) {
			if ( 'chatgpt' === $record['provider'] ) { ?><form method="post"><?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?><input type="hidden" name="intent" value="disconnect"><?php submit_button( 'Disconnect ChatGPT at this scope', 'secondary' ); ?></form><?php }
			$models = $service->subscription_models();
			if ( is_wp_error( $models ) ) { echo '<p>' . esc_html( $models->get_error_message() ) . '</p>'; }
			else { ?>
		<form method="post"><?php wp_nonce_field( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) ); ?><input type="hidden" name="intent" value="model">
		<p><label>ChatGPT text model <select name="subscription_model"><?php if ( 'codex' === $record['provider'] ) { ?><option value="" <?php selected( $record['model'] ?? '', '' ); ?>>Codex default</option><?php } foreach ( $models as $model ) { ?><option value="<?php echo esc_attr( $model['id'] ); ?>" <?php selected( $record['model'] ?? '', $model['id'] ); ?>><?php echo esc_html( $model['label'] ); ?></option><?php } ?></select></label></p>
		<?php submit_button( 'Save text model', 'secondary' ); ?></form>
		<?php } } ?>
		<p>Subscription text requests use the connected account’s available models. Images, audio and Decisions are not enabled by this connection. No paid API-key fallback is used. Review access and limits in <a href="https://chatgpt.com/settings/usage" target="_blank" rel="noopener noreferrer">ChatGPT usage settings</a>.</p>
		</div>
		<?php
	}
}
