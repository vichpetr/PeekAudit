<?php
/**
 * Abilities and the plugin's own MCP server against a real WordPress; no other plugin is loaded.
 *
 * @package WpAuditReader
 */

use WpAuditReader\Abilities;
use WpAuditReader\AccessGuard;
use WpAuditReader\Role;
use WpAuditReader\Settings;
use WpAuditReader\Tests\SchemaAssertions;

/**
 * Abilities and MCP tests.
 */
final class AbilitiesTest extends WP_UnitTestCase {

	use SchemaAssertions;

	/**
	 * Server variables restored after each test.
	 *
	 * @var array<string,mixed>
	 */
	private $server;

	/**
	 * Enables access over HTTPS, offline, and starts a fresh REST server.
	 */
	public function set_up(): void {
		parent::set_up();
		Role::register();
		AccessGuard::reset();
		$this->server = $_SERVER;

		$_SERVER['HTTPS']       = 'on';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		update_option( Settings::OPTION, array( 'enabled' => true ) );
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'offline', 'Offline in tests.' );
			}
		);

		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Restores state.
	 */
	public function tear_down(): void {
		$_SERVER                   = $this->server;
		$GLOBALS['wp_rest_server'] = null;
		AccessGuard::reset();
		parent::tear_down();
	}

	/**
	 * Signs in the audit reader as an Application Password user would be.
	 *
	 * @param string $role Role.
	 */
	private function sign_in( string $role = Role::NAME ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		AccessGuard::remember_app_password_user( get_user_by( 'id', $user_id ) );

		return $user_id;
	}

	/**
	 * Sends a JSON-RPC request to the plugin's MCP endpoint.
	 *
	 * @param string               $method  JSON-RPC method.
	 * @param array<string,mixed>  $params  Params.
	 * @param array<string,string> $headers Extra headers.
	 * @return WP_REST_Response
	 */
	private function mcp( string $method, array $params = array(), array $headers = array() ) {
		$request = new WP_REST_Request( 'POST', '/' . Abilities::REST_NAMESPACE . '/' . Abilities::REST_ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => $method,
					'params'  => (object) $params,
				)
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Response body as a plain array.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string,mixed>
	 */
	private function body( $response ): array {
		return (array) json_decode( (string) wp_json_encode( $response->get_data() ), true );
	}

	/**
	 * Exactly the fixed list of abilities is registered, all read-only and not offered to other MCP servers.
	 */
	public function test_fixed_ability_list(): void {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( 0 === strpos( $ability->get_name(), Abilities::NAMESPACE_SLUG . '/' ) ) {
				$names[] = $ability->get_name();
				$meta    = $ability->get_meta();

				$this->assertTrue( $meta['annotations']['readonly'], $ability->get_name() );
				$this->assertFalse( $meta['annotations']['destructive'], $ability->get_name() );
				$this->assertFalse( $meta['mcp']['public'], $ability->get_name() );
				$this->assertNotEmpty( $ability->get_description() );
			}
		}
		sort( $names );
		$expected = Abilities::ability_names();
		sort( $expected );

		$this->assertSame( $expected, $names );
		$this->assertNotEmpty( $names );
	}

	/**
	 * Every ability runs for the audit reader and its output satisfies the schemas.
	 */
	public function test_every_ability_runs_and_matches_schema(): void {
		$this->sign_in();

		foreach ( Abilities::services() as $service ) {
			$ability = wp_get_ability( Abilities::NAMESPACE_SLUG . '/' . $service->name() );
			$this->assertNotNull( $ability, $service->name() );

			$output = $ability->execute( array() );

			$this->assertNotWPError( $output, $service->name() );
			$this->assert_matches_schema( $output );
			$this->assert_matches_schema( $output['data'], $service->data_schema() );
		}
	}

	/**
	 * Abilities refuse everyone but the audit reader.
	 */
	public function test_abilities_refuse_other_users(): void {
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$ability = wp_get_ability( 'wp-audit-reader/environment' );

		wp_set_current_user( 0 );
		$this->assertWPError( $ability->execute( array() ) );

		$this->sign_in( 'administrator' );
		$this->assertWPError( $ability->execute( array() ) );
	}

	/**
	 * The MCP tool list is exactly the code's list, with no tool that could write.
	 */
	public function test_mcp_tool_list_is_exact(): void {
		$this->sign_in();

		$response = $this->mcp( 'tools/list' );
		$data     = $this->body( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$tools = array_column( $data['result']['tools'], null, 'name' );
		ksort( $tools );

		$expected = array_map(
			static function ( string $name ): string {
				return str_replace( '/', '-', $name );
			},
			Abilities::ability_names()
		);
		sort( $expected );

		$this->assertSame( $expected, array_keys( $tools ) );
		foreach ( $tools as $name => $tool ) {
			$hints = $tool['annotations'] ?? array();
			$this->assertTrue( $hints['readOnlyHint'] ?? false, "$name must be read-only" );
			$this->assertFalse( $hints['destructiveHint'] ?? true, "$name must not be destructive" );
		}
	}

	/**
	 * A tool call over MCP returns the envelope.
	 */
	public function test_mcp_tool_call(): void {
		$this->sign_in();

		$response = $this->mcp(
			'tools/call',
			array(
				'name'      => 'wp-audit-reader-environment',
				'arguments' => (object) array(),
			)
		);
		$data     = $this->body( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertArrayHasKey( 'result', $data, (string) wp_json_encode( $data ) );
		$payload = $data['result']['structuredContent'];

		$this->assertFalse( $data['result']['isError'] );
		$this->assertSame( $payload, json_decode( $data['result']['content'][0]['text'], true ) );
		$this->assert_matches_schema( $payload );
	}

	/**
	 * A client opens with initialize and gets no session, because the server keeps none.
	 */
	public function test_mcp_initialize(): void {
		$this->sign_in();

		$response = $this->mcp( 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
		$data     = $this->body( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( '2025-06-18', $data['result']['protocolVersion'] );
		$this->assertSame( WPAR_VERSION, $data['result']['serverInfo']['version'] );
		$this->assertArrayNotHasKey( 'mcp-session-id', array_change_key_case( $response->get_headers(), CASE_LOWER ) );
	}

	/**
	 * A client of the stateless revision calls a tool without any handshake.
	 */
	public function test_mcp_stateless_tool_call(): void {
		$this->sign_in();

		$response = $this->mcp(
			'tools/call',
			array(
				'name'  => 'wp-audit-reader-cron',
				'_meta' => array(
					'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
					'io.modelcontextprotocol/clientCapabilities' => (object) array(),
				),
			),
			array(
				'MCP-Protocol-Version' => '2026-07-28',
				'Mcp-Method'           => 'tools/call',
				'Mcp-Name'             => 'wp-audit-reader-cron',
			)
		);
		$data     = $this->body( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'complete', $data['result']['resultType'] );
		$this->assert_matches_schema( $data['result']['structuredContent'] );
	}

	/**
	 * Input outside the schema is refused before the service runs, and only the listed tools can be called.
	 */
	public function test_mcp_refuses_bad_calls(): void {
		$this->sign_in();

		$data = $this->body(
			$this->mcp(
				'tools/call',
				array(
					'name'      => 'wp-audit-reader-cron',
					'arguments' => array( 'limit' => 0 ),
				)
			)
		);
		$this->assertTrue( $data['result']['isError'] );
		$this->assertArrayNotHasKey( 'structuredContent', $data['result'] );

		foreach ( array( 'wp-audit-reader/cron', 'wp-audit-reader-nothing', 'mcp-adapter-execute-ability' ) as $name ) {
			$data = $this->body( $this->mcp( 'tools/call', array( 'name' => $name ) ) );
			$this->assertSame( -32602, $data['error']['code'], $name );
		}
	}

	/**
	 * Every method but POST answers 405, after the access guard.
	 */
	public function test_only_post_is_served(): void {
		foreach ( array( 'GET', 'DELETE', 'PUT', 'PATCH' ) as $method ) {
			AccessGuard::reset();
			wp_set_current_user( 0 );
			$request = new WP_REST_Request( $method, '/audit-reader/mcp' );
			$this->assertSame( 401, rest_do_request( $request )->get_status(), $method );

			AccessGuard::reset();
			$this->sign_in();
			$request  = new WP_REST_Request( $method, '/audit-reader/mcp' );
			$response = rest_do_request( $request );
			$this->assertSame( 405, $response->get_status(), $method );

			$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			$this->assertSame( 'POST', $response->get_headers()['Allow'], $method );
		}
	}

	/**
	 * A page of a foreign origin is refused even with valid credentials; the site itself and local tools are not.
	 */
	public function test_foreign_origin_is_refused(): void {
		$this->sign_in();

		$this->assertSame( 403, $this->mcp( 'ping', array(), array( 'Origin' => 'https://evil.example' ) )->get_status() );
		$this->assertSame( 403, $this->mcp( 'ping', array(), array( 'Origin' => 'null' ) )->get_status() );
		$this->assertSame( 200, $this->mcp( 'ping', array(), array( 'Origin' => home_url() ) )->get_status() );
		$this->assertSame( 200, $this->mcp( 'ping', array(), array( 'Origin' => 'http://localhost:6274' ) )->get_status() );
	}

	/**
	 * Denials keep their real status over HTTP.
	 */
	public function test_denials_keep_status_codes(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->mcp( 'tools/list' )->get_status() );

		AccessGuard::reset();
		$this->sign_in( 'subscriber' );
		$this->assertSame( 403, $this->mcp( 'tools/list' )->get_status() );

		AccessGuard::reset();
		$this->sign_in();
		update_option( Settings::OPTION, array( 'enabled' => false ) );
		$this->assertSame( 403, $this->mcp( 'tools/list' )->get_status() );

		AccessGuard::reset();
		update_option(
			Settings::OPTION,
			array(
				'enabled'    => true,
				'rate_limit' => 1,
			)
		);
		$this->sign_in();
		$this->mcp( 'tools/list' );
		$second = $this->mcp( 'tools/list' );
		$error  = AccessGuard::last_error();
		$this->assertSame( 429, $second->get_status(), (string) wp_json_encode( $second->get_data() ) . ' last=' . ( $error ? $error->get_error_code() : 'none' ) );
	}
}
