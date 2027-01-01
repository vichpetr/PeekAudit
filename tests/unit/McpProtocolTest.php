<?php
/**
 * Tests for the MCP protocol layer.
 *
 * @package WpAuditReader
 */

use PHPUnit\Framework\TestCase;
use WpAuditReader\Mcp\Protocol;

/**
 * Protocol tests.
 */
final class McpProtocolTest extends TestCase {

	private const META = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => array(),
	);

	/**
	 * Names and arguments the tool runner received.
	 *
	 * @var array<int,array{0:string,1:array<mixed>}>
	 */
	private $calls = array();

	/**
	 * Sends a raw body.
	 *
	 * @param string               $body    Body.
	 * @param array<string,string> $headers Headers.
	 * @return array{status:int,body:array<string,mixed>|null}
	 */
	private function raw( string $body, array $headers = array() ): array {
		$protocol = new Protocol(
			array(
				'name'    => 'test',
				'version' => '1',
			),
			'Hint.',
			array(
				array(
					'name'        => 'one',
					'inputSchema' => array( 'type' => 'object' ),
				),
			),
			function ( string $name, array $arguments ): array {
				$this->calls[] = array( $name, $arguments );

				return array(
					'content' => array(),
					'isError' => false,
				);
			}
		);
		$answer   = $protocol->handle( $body, $headers );

		return array(
			'status' => $answer['status'],
			'body'   => null === $answer['body'] ? null : json_decode( (string) json_encode( $answer['body'] ), true ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in unit tests.
		);
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $method  Method.
	 * @param array<string,mixed>  $params  Parameters.
	 * @param array<string,string> $headers Headers.
	 * @return array{status:int,body:array<string,mixed>|null}
	 */
	private function send( string $method, array $params = array(), array $headers = array() ): array {
		return $this->raw(
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in unit tests.
				array(
					'jsonrpc' => '2.0',
					'id'      => 7,
					'method'  => $method,
					'params'  => $params,
				)
			),
			$headers
		);
	}

	/**
	 * Sends a request of the stateless revision with matching headers.
	 *
	 * @param string                    $method   Method.
	 * @param array<string,mixed>       $params   Parameters.
	 * @param array<string,string|null> $override Headers to replace.
	 * @return array{status:int,body:array<string,mixed>|null}
	 */
	private function stateless( string $method, array $params = array(), array $override = array() ): array {
		return $this->send(
			$method,
			$params + array( '_meta' => self::META ),
			$override + array(
				'mcp-protocol-version' => '2026-07-28',
				'mcp-method'           => $method,
			)
		);
	}

	/**
	 * A known version is confirmed, an unknown one is answered with the newest that has a handshake.
	 */
	public function test_initialize_negotiates_the_version(): void {
		foreach ( Protocol::HANDSHAKE_VERSIONS as $version ) {
			$answer = $this->send( 'initialize', array( 'protocolVersion' => $version ) );
			$this->assertSame( $version, $answer['body']['result']['protocolVersion'] );
		}
		foreach ( array( '1999-01-01', array(), null, '2026-07-28' ) as $version ) {
			$answer = $this->send( 'initialize', array( 'protocolVersion' => $version ) );
			$this->assertSame( 200, $answer['status'] );
			$this->assertSame( '2025-11-25', $answer['body']['result']['protocolVersion'] );
		}
	}

	/**
	 * Empty objects stay objects in JSON.
	 */
	public function test_empty_objects_are_encoded_as_objects(): void {
		$protocol = new Protocol( array(), '', array(), 'strval' );

		$ping = $protocol->handle( '{"jsonrpc":"2.0","id":"a","method":"ping"}' );
		$this->assertSame( '{"jsonrpc":"2.0","id":"a","result":{}}', json_encode( $ping['body'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in unit tests.

		$init = $protocol->handle( '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}' );
		$this->assertStringContainsString( '"capabilities":{"tools":{}}', (string) json_encode( $init['body'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- no WordPress in unit tests.
	}

	/**
	 * Only listed tools run, with the arguments given.
	 */
	public function test_tools(): void {
		$this->assertSame( 'one', $this->send( 'tools/list' )['body']['result']['tools'][0]['name'] );

		$answer = $this->send(
			'tools/call',
			array(
				'name'      => 'one',
				'arguments' => array( 'a' => 1 ),
			)
		);
		$this->assertFalse( $answer['body']['result']['isError'] );
		$this->assertArrayNotHasKey( 'resultType', $answer['body']['result'] );
		$this->assertSame( array( array( 'one', array( 'a' => 1 ) ) ), $this->calls );

		foreach ( array(
			array( 'name' => 'two' ),
			array( 'name' => array( 'one' ) ),
			array(),
			array(
				'name'      => 'one',
				'arguments' => 'x',
			),
		) as $params ) {
			$this->assertSame( Protocol::INVALID_PARAMS, $this->send( 'tools/call', $params )['body']['error']['code'] );
		}
		$this->assertCount( 1, $this->calls );
	}

	/**
	 * Messages that expect no answer get none and run nothing.
	 */
	public function test_notifications_and_responses_are_accepted(): void {
		foreach ( array(
			'{"jsonrpc":"2.0","method":"notifications/initialized"}',
			'{"jsonrpc":"2.0","method":"tools/call","params":{"name":"one"}}',
			'{"jsonrpc":"2.0","id":1,"result":{}}',
		) as $body ) {
			$this->assertSame(
				array(
					'status' => 202,
					'body'   => null,
				),
				$this->raw( $body )
			);
		}
		$this->assertSame( array(), $this->calls );
	}

	/**
	 * Malformed messages and batches are refused.
	 */
	public function test_malformed_messages(): void {
		foreach ( array(
			''                                            => Protocol::PARSE_ERROR,
			'{'                                           => Protocol::PARSE_ERROR,
			'"x"'                                         => Protocol::PARSE_ERROR,
			'[]'                                          => Protocol::INVALID_REQUEST,
			'[{"jsonrpc":"2.0","id":1,"method":"ping"}]'  => Protocol::INVALID_REQUEST,
			'{"id":1,"method":"ping"}'                    => Protocol::INVALID_REQUEST,
			'{"jsonrpc":"2.0","id":null,"method":"ping"}' => Protocol::INVALID_REQUEST,
			'{"jsonrpc":"2.0","id":[1],"method":"ping"}'  => Protocol::INVALID_REQUEST,
			'{"jsonrpc":"2.0","id":1}'                    => Protocol::INVALID_REQUEST,
			'{"jsonrpc":"2.0","id":1,"method":{"a":1}}'   => Protocol::INVALID_REQUEST,
			'{"jsonrpc":"2.0","id":1,"method":"ping","params":"x"}' => Protocol::INVALID_PARAMS,
		) as $body => $code ) {
			$answer = $this->raw( (string) $body );
			$this->assertSame( 400, $answer['status'], (string) $body );
			$this->assertSame( $code, $answer['body']['error']['code'], (string) $body );
		}
	}

	/**
	 * Other methods do not exist, and an unknown version in the header is refused.
	 */
	public function test_unknown_method_and_version(): void {
		foreach ( array( 'resources/list', 'prompts/list', 'server/discover', 'logging/setLevel' ) as $method ) {
			$answer = $this->send( $method );
			$this->assertSame( 200, $answer['status'] );
			$this->assertSame( Protocol::METHOD_NOT_FOUND, $answer['body']['error']['code'] );
		}

		$answer = $this->send( 'ping', array(), array( 'mcp-protocol-version' => '1999-01-01' ) );
		$this->assertSame( 400, $answer['status'] );
		$this->assertSame( Protocol::UNSUPPORTED_VERSION, $answer['body']['error']['code'] );
	}

	/**
	 * A stateless client discovers the server, lists and calls tools without a handshake.
	 */
	public function test_stateless_requests(): void {
		$discover = $this->stateless( 'server/discover' )['body']['result'];
		$this->assertSame( array( '2026-07-28' ), $discover['supportedVersions'] );
		$this->assertSame( 'complete', $discover['resultType'] );
		$this->assertSame( 'private', $discover['cacheScope'] );
		$this->assertSame( 'test', $discover['_meta']['io.modelcontextprotocol/serverInfo']['name'] );

		$list = $this->stateless( 'tools/list' )['body']['result'];
		$this->assertSame( 0, $list['ttlMs'] );
		$this->assertCount( 1, $list['tools'] );

		foreach ( array( 'one', '=?base64?b25l?=' ) as $header ) {
			$call = $this->stateless( 'tools/call', array( 'name' => 'one' ), array( 'mcp-name' => $header ) );
			$this->assertSame( 'complete', $call['body']['result']['resultType'] );
		}
		$this->assertCount( 2, $this->calls );

		$this->assertSame( 404, $this->stateless( 'initialize' )['status'] );
	}

	/**
	 * Headers that are missing or contradict the body are refused and nothing runs.
	 */
	public function test_stateless_headers_must_match(): void {
		foreach ( array(
			array( 'mcp-protocol-version' => null ),
			array( 'mcp-protocol-version' => '2025-11-25' ),
			array( 'mcp-method' => null ),
			array( 'mcp-method' => 'tools/list' ),
			array( 'mcp-name' => null ),
			array( 'mcp-name' => 'two' ),
			array( 'mcp-name' => '=?base64?!!?=' ),
		) as $override ) {
			$answer = $this->stateless( 'tools/call', array( 'name' => 'one' ), $override + array( 'mcp-name' => 'one' ) );
			$this->assertSame( 400, $answer['status'] );
			$this->assertSame( Protocol::HEADER_MISMATCH, $answer['body']['error']['code'] );
		}
		$this->assertSame( array(), $this->calls );
	}

	/**
	 * An incomplete description or an unknown version is refused; the versions on offer are named.
	 */
	public function test_stateless_version_errors(): void {
		$headers = array( 'mcp-protocol-version' => '2026-07-28' );
		$this->assertSame( Protocol::INVALID_PARAMS, $this->send( 'tools/list', array(), $headers )['body']['error']['code'] );
		$this->assertSame( Protocol::INVALID_PARAMS, $this->send( 'tools/list', array( '_meta' => array( 'io.modelcontextprotocol/protocolVersion' => '2026-07-28' ) ), $headers )['body']['error']['code'] );

		$answer = $this->send(
			'tools/list',
			array( '_meta' => array( 'io.modelcontextprotocol/protocolVersion' => '2099-01-01' ) + self::META ),
			array( 'mcp-protocol-version' => '2099-01-01' )
		);
		$this->assertSame( 400, $answer['status'] );
		$this->assertSame( Protocol::UNSUPPORTED_VERSION, $answer['body']['error']['code'] );
		$this->assertSame( array( '2026-07-28' ), $answer['body']['error']['data']['supported'] );
	}

	/**
	 * A client set up before the plugin was renamed calls a tool by its former name.
	 */
	public function test_former_tool_name_runs_the_renamed_tool(): void {
		$calls    = array();
		$protocol = new Protocol(
			array(
				'name'    => 'test',
				'version' => '1',
			),
			'Hint.',
			array( array( 'name' => 'peekaudit-cron' ) ),
			static function ( string $name ) use ( &$calls ): array {
				$calls[] = $name;

				return array( 'content' => array() );
			}
		);

		foreach ( array( 'wp-audit-reader-cron', 'wp-audit-reader-write', 'wp-audit-reader-' ) as $name ) {
			$answers[] = $protocol->handle(
				(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit tests run without WordPress.
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'tools/call',
						'params'  => array( 'name' => $name ),
					)
				),
				array()
			)['body'];
		}

		$this->assertSame( array( 'peekaudit-cron' ), $calls );
		$this->assertArrayHasKey( 'result', $answers[0] );
		$this->assertSame( Protocol::INVALID_PARAMS, $answers[1]['error']['code'] );
		$this->assertSame( Protocol::INVALID_PARAMS, $answers[2]['error']['code'] );
	}
}
