<?php
/**
 * Administration page: Tools, PeekAudit.
 *
 * @package WpAuditReader
 */

namespace WpAuditReader;

/**
 * Shows what the plugin exposes, lets an administrator switch access on and off, edit settings and read the request log.
 * Nothing shown here is ever returned to the agent except the single value "enabled".
 */
final class Admin {

	public const SLUG          = 'peekaudit';
	public const ACTION_SAVE   = 'wpar_save';
	public const ACTION_TOGGLE = 'wpar_toggle';
	public const ACTION_REVOKE = 'wpar_oauth_revoke';
	public const ACTION_CHECK  = 'wpar_oauth_check';

	/**
	 * Registers the hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPAR_FILE ), array( self::class, 'action_links' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( self::class, 'handle_save' ) );
		add_action( 'admin_post_' . self::ACTION_TOGGLE, array( self::class, 'handle_toggle' ) );
		add_action( 'admin_post_' . self::ACTION_REVOKE, array( self::class, 'handle_revoke' ) );
		add_action( 'admin_post_' . self::ACTION_CHECK, array( self::class, 'handle_check_discovery' ) );
	}

	/**
	 * Revokes one OAuth authorization, or all of them.
	 */
	public static function handle_revoke(): void {
		self::authorize( self::ACTION_REVOKE );

		$grant = isset( $_POST['grant_id'] ) ? sanitize_text_field( wp_unslash( $_POST['grant_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize().
		$store = new OAuth\TokenStore();

		if ( '' === $grant ) {
			$store->revoke_all();
			self::back( 'revoked_all' );

			return;
		}

		$store->revoke_grant( $grant );
		self::back( 'revoked' );
	}

	/**
	 * Checks that the OAuth discovery document is reachable from outside, as an AI service will fetch it.
	 */
	public static function handle_check_discovery(): void {
		self::authorize( self::ACTION_CHECK );

		$response = wp_remote_get( OAuth\Metadata::issuer() . '/.well-known/' . OAuth\Metadata::AUTHORIZATION_SERVER, array( 'timeout' => 8 ) );
		$body     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$ok       = is_array( $body ) && ( $body['issuer'] ?? null ) === OAuth\Metadata::issuer();

		self::back( $ok ? 'discovery_ok' : 'discovery_failed' );
	}

	/**
	 * Adds a link to the settings to the plugin's row in the list of plugins.
	 *
	 * @param string[]|mixed $links Links of the row.
	 * @return string[]
	 */
	public static function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();

		if ( current_user_can( 'manage_options' ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ), esc_html__( 'Settings', 'peekaudit' ) ) );
		}

		return $links;
	}

	/**
	 * Adds the page under Tools.
	 */
	public static function menu(): void {
		add_management_page( __( 'PeekAudit', 'peekaudit' ), __( 'PeekAudit', 'peekaudit' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Saves the settings form.
	 */
	public static function handle_save(): void {
		self::authorize( self::ACTION_SAVE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in authorize(); every value is normalized by Settings::sanitize().
		$raw = isset( $_POST['wpar'] ) && is_array( $_POST['wpar'] ) ? wp_unslash( $_POST['wpar'] ) : array();
		update_option( Settings::OPTION, Settings::sanitize( $raw ) );

		self::back( 'saved' );
	}

	/**
	 * Turns access on or off.
	 */
	public static function handle_toggle(): void {
		self::authorize( self::ACTION_TOGGLE );

		$settings            = Settings::all();
		$settings['enabled'] = isset( $_POST['enable'] ) && '1' === $_POST['enable']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize().
		update_option( Settings::OPTION, $settings );

		self::back( $settings['enabled'] ? 'enabled' : 'disabled' );
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'peekaudit' ), '', array( 'response' => 403 ) );
		}

		$settings = Settings::all();
		$role     = Role::status();
		$post_url = admin_url( 'admin-post.php' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'PeekAudit', 'peekaudit' ); ?></h1>
				<?php self::notice(); ?>

			<h2><?php esc_html_e( 'Status', 'peekaudit' ); ?></h2>
			<p>
				<strong><?php echo $settings['enabled'] ? esc_html__( 'Access is ON', 'peekaudit' ) : esc_html__( 'Access is OFF', 'peekaudit' ); ?></strong>
				<?php echo $role['minimal'] ? '' : ' - ' . esc_html__( 'the audit_reader role is missing or has extra capabilities; deactivate and activate the plugin to reset it.', 'peekaudit' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_TOGGLE ); ?>">
				<input type="hidden" name="enable" value="<?php echo $settings['enabled'] ? '0' : '1'; ?>">
				<?php wp_nonce_field( self::ACTION_TOGGLE ); ?>
				<?php submit_button( $settings['enabled'] ? __( 'Disable access', 'peekaudit' ) : __( 'Enable access', 'peekaudit' ), $settings['enabled'] ? 'delete' : 'primary', 'submit', false ); ?>
			</form>
			<p>
				<a href="<?php echo esc_url( admin_url( 'users.php?role=' . Role::NAME ) ); ?>"><?php esc_html_e( 'Audit Reader users', 'peekaudit' ); ?></a>
				| <a href="<?php echo esc_url( admin_url( 'profile.php#application-passwords-section' ) ); ?>"><?php esc_html_e( 'Create an Application Password (on the user\'s profile)', 'peekaudit' ); ?></a>
			</p>

			<h2><?php esc_html_e( 'What is exposed', 'peekaudit' ); ?></h2>
			<table class="widefat striped">
				<?php foreach ( Abilities::services() as $service ) : ?>
					<tr>
						<td><code><?php echo esc_html( Abilities::NAMESPACE_SLUG . '/' . $service->name() ); ?></code></td>
						<td><?php echo esc_html( self::summary( $service->name() ) ?? $service->description() ); ?></td>
					</tr>
				<?php endforeach; ?>
			</table>

			<h2><?php esc_html_e( 'Settings', 'peekaudit' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>">
				<?php wp_nonce_field( self::ACTION_SAVE ); ?>
				<table class="form-table" role="presentation">
					<?php self::field_checkbox( 'enabled', __( 'Allow access', 'peekaudit' ), (bool) $settings['enabled'] ); ?>
					<?php self::field_checkbox( 'rest_enabled', __( 'Also offer the tools as read-only REST routes (GET /wp-json/audit-reader/v1/&lt;tool&gt;, Application Password only)', 'peekaudit' ), (bool) $settings['rest_enabled'] ); ?>
					<?php self::field_checkbox( 'oauth_enabled', __( 'Allow AI connectors to sign in with OAuth (for example ChatGPT)', 'peekaudit' ), (bool) $settings['oauth_enabled'] ); ?>
					<?php self::field_list( 'oauth_hosts', __( 'Other applications allowed to sign in with OAuth (host names, one per line, for example hub.example.org; the known AI services are always allowed)', 'peekaudit' ), $settings['oauth_hosts'] ); ?>
						<?php self::field_checkbox( 'show_user_emails', __( 'Show user e-mail addresses in the users audit', 'peekaudit' ), (bool) $settings['show_user_emails'] ); ?>
					<tr>
						<th scope="row"><label for="wpar-rate"><?php esc_html_e( 'Requests per minute', 'peekaudit' ); ?></label></th>
						<td><input id="wpar-rate" type="number" min="<?php echo (int) Settings::MIN_RATE_LIMIT; ?>" max="<?php echo (int) Settings::MAX_RATE_LIMIT; ?>" name="wpar[rate_limit]" value="<?php echo (int) $settings['rate_limit']; ?>"></td>
					</tr>
					<?php self::field_list( 'trusted_proxies', __( 'Trusted proxies (addresses or ranges of reverse proxies whose X-Forwarded-For header may be believed; empty = none)', 'peekaudit' ), $settings['trusted_proxies'] ); ?>
					<?php self::field_list( 'ip_allowlist', __( 'Allowed IP addresses or ranges (one per line, empty = any)', 'peekaudit' ), $settings['ip_allowlist'] ); ?>
					<?php self::field_list( 'suspicious_words', __( 'Extra suspicious words', 'peekaudit' ), $settings['suspicious_words'] ); ?>
					<?php self::field_list( 'allowed_domains', __( 'Allowed external domains', 'peekaudit' ), $settings['allowed_domains'] ); ?>
					<?php
					if ( Plugin::has_updater() ) {
						self::field_checkbox( 'github_updates', __( 'Offer updates from GitHub Releases (checked against a signed manifest; never installed automatically)', 'peekaudit' ), (bool) $settings['github_updates'] );
					}
					?>
					<?php self::field_list( 'extra_patterns', __( 'Extra redaction patterns (regular expressions with delimiters)', 'peekaudit' ), $settings['extra_patterns'] ); ?>
				</table>
				<?php submit_button(); ?>
			</form>

			<?php if ( $settings['oauth_enabled'] ) : ?>
					<?php self::render_oauth( $post_url ); ?>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Recent requests', 'peekaudit' ); ?></h2>
			<p><?php esc_html_e( 'The last 200 requests of the past 30 days: time, ability, result and duration. No data and no addresses are logged.', 'peekaudit' ); ?></p>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Time (UTC)', 'peekaudit' ); ?></th><th><?php esc_html_e( 'Ability', 'peekaudit' ); ?></th><th><?php esc_html_e( 'Result', 'peekaudit' ); ?></th><th><?php esc_html_e( 'ms', 'peekaudit' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( array_reverse( QueryLog::all() ) as $entry ) : ?>
					<tr>
						<td><?php echo esc_html( $entry['time'] ); ?></td>
						<td><code><?php echo esc_html( $entry['ability'] ); ?></code></td>
						<td><?php echo esc_html( $entry['result'] ); ?></td>
						<td><?php echo (int) $entry['duration_ms']; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Short translated description of a tool for the administrator. The longer one sent to the agent stays in English.
	 *
	 * @param string $name Tool name.
	 */
	private static function summary( string $name ): ?string {
		$summaries = array(
			'self-check'       => __( 'Plugin version, hash of its files and state of the audit role', 'peekaudit' ),
			'environment'      => __( 'WordPress, PHP and server versions and basic security settings', 'peekaudit' ),
			'plugins-themes'   => __( 'Installed plugins and themes, their versions and updates', 'peekaudit' ),
			'core-integrity'   => __( 'WordPress core files compared with the official checksums', 'peekaudit' ),
			'plugin-integrity' => __( 'Files of WordPress.org plugins compared with the official checksums', 'peekaudit' ),
			'suspicious-files' => __( 'Suspicious files and code patterns; only the path, line and pattern name, never the code', 'peekaudit' ),
			'content-scan'     => __( 'Hidden links, foreign scripts and spam words in the content', 'peekaudit' ),
			'users-access'     => __( 'Accounts, roles and Application Passwords (never the passwords themselves)', 'peekaudit' ),
			'configuration'    => __( 'Redacted .htaccess and robots.txt, permissions of wp-config.php, publicly readable files and Site Health results', 'peekaudit' ),
			'cron'             => __( 'Scheduled tasks', 'peekaudit' ),
			'database'         => __( 'Table sizes, revisions and autoloaded options, never their content', 'peekaudit' ),
			'debug-log'        => __( 'Errors from the debug log, with addresses and secrets removed', 'peekaudit' ),
		);

		return $summaries[ $name ] ?? null;
	}

	/**
	 * Prints the outcome of the last action.
	 */
	private static function notice(): void {
		$messages = array(
			'saved'            => array( 'success', __( 'Settings saved.', 'peekaudit' ) ),
			'enabled'          => array( 'success', __( 'Access is on.', 'peekaudit' ) ),
			'disabled'         => array( 'success', __( 'Access is off.', 'peekaudit' ) ),
			'revoked'          => array( 'success', __( 'The authorization was revoked.', 'peekaudit' ) ),
			'revoked_all'      => array( 'success', __( 'All authorizations were revoked.', 'peekaudit' ) ),
			'discovery_ok'     => array( 'success', __( 'The discovery document is reachable.', 'peekaudit' ) ),
			'discovery_failed' => array( 'error', __( 'The discovery document is not reachable. AI services fetch it from the root of the site (/.well-known/); check the web server rules and redirects for that path.', 'peekaudit' ) ),
		);

		$code = isset( $_GET['wpar_notice'] ) ? sanitize_key( wp_unslash( $_GET['wpar_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects a fixed message.

		if ( isset( $messages[ $code ] ) ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $messages[ $code ][0] ), esc_html( $messages[ $code ][1] ) );
		}
	}

	/**
	 * Prints the OAuth section: addresses to give to an AI service, and the live authorizations.
	 *
	 * @param string $post_url Address of admin-post.php.
	 */
	private static function render_oauth( string $post_url ): void {
		$grants  = ( new OAuth\TokenStore() )->grants();
		$clients = new OAuth\ClientStore();
		?>
		<h2><?php esc_html_e( 'AI connectors (OAuth)', 'peekaudit' ); ?></h2>
		<p><?php esc_html_e( 'Give this address to the AI service as the server URL. The service registers itself and sends you here to approve it; no password is copied.', 'peekaudit' ); ?></p>
		<p><code><?php echo esc_html( OAuth\Metadata::resource() ); ?></code></p>
		<form method="post" action="<?php echo esc_url( $post_url ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CHECK ); ?>">
			<?php wp_nonce_field( self::ACTION_CHECK ); ?>
			<?php submit_button( __( 'Check that the discovery document is reachable', 'peekaudit' ), 'secondary', 'submit', false ); ?>
		</form>

		<h3><?php esc_html_e( 'Active authorizations', 'peekaudit' ); ?></h3>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Application', 'peekaudit' ); ?></th><th><?php esc_html_e( 'Acts as', 'peekaudit' ); ?></th><th><?php esc_html_e( 'Approved (UTC)', 'peekaudit' ); ?></th><th></th></tr></thead>
			<tbody>
			<?php if ( array() === $grants ) : ?>
				<tr><td colspan="4"><?php esc_html_e( 'None.', 'peekaudit' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $grants as $grant ) : ?>
				<?php
				$client = $clients->get( $grant['client_id'] );
				$user   = get_userdata( $grant['user_id'] );
				?>
				<tr>
					<td><?php echo esc_html( null !== $client && '' !== $client['client_name'] ? $client['client_name'] : __( 'Unknown application', 'peekaudit' ) ); ?></td>
					<td><?php echo esc_html( $user ? $user->user_login : '-' ); ?></td>
					<td><?php echo esc_html( gmdate( 'Y-m-d H:i', $grant['created'] ) ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( $post_url ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_REVOKE ); ?>">
							<input type="hidden" name="grant_id" value="<?php echo esc_attr( $grant['grant_id'] ); ?>">
							<?php wp_nonce_field( self::ACTION_REVOKE ); ?>
							<?php submit_button( __( 'Revoke', 'peekaudit' ), 'delete small', 'submit', false ); ?>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( array() !== $grants ) : ?>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_REVOKE ); ?>">
				<?php wp_nonce_field( self::ACTION_REVOKE ); ?>
				<?php submit_button( __( 'Revoke all', 'peekaudit' ), 'delete', 'submit', false ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Prints a checkbox row.
	 *
	 * @param string $key     Setting key.
	 * @param string $label   Label.
	 * @param bool   $checked Current value.
	 */
	private static function field_checkbox( string $key, string $label, bool $checked ): void {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td><input type="checkbox" name="wpar[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $checked ); ?>></td>
		</tr>
		<?php
	}

	/**
	 * Prints a one-item-per-line textarea row.
	 *
	 * @param string   $key    Setting key.
	 * @param string   $label  Label.
	 * @param string[] $values Current values.
	 */
	private static function field_list( string $key, string $label, array $values ): void {
		?>
		<tr>
			<th scope="row"><label for="wpar-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td><textarea id="wpar-<?php echo esc_attr( $key ); ?>" name="wpar[<?php echo esc_attr( $key ); ?>]" rows="4" class="large-text code"><?php echo esc_textarea( implode( "\n", $values ) ); ?></textarea></td>
		</tr>
		<?php
	}

	/**
	 * Checks capability and nonce; dies otherwise.
	 *
	 * @param string $action Nonce action.
	 */
	private static function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'peekaudit' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirects back to the page with a notice code.
	 *
	 * @param string $notice Notice code.
	 */
	private static function back( string $notice ): void {
		if ( wp_safe_redirect( add_query_arg( 'wpar_notice', $notice, admin_url( 'tools.php?page=' . self::SLUG ) ) ) ) {
			exit;
		}
	}
}
