<?php
/**
 * The Model Context Protocol, reduced to what a read-only tool server needs.
 *
 * @package WpAuditReader
 */

namespace WpAuditReader\Mcp;

use WpAuditReader\Abilities;

/**
 * Answers one HTTP POST of the Streamable HTTP transport with one JSON object. Keeps no session and no state.
 *
 * Two generations of the protocol share the endpoint: clients that open with "initialize" (revisions up to
 * 2025-11-25) and clients that describe themselves in "_meta" of every request (2026-07-28). The second kind also
 * repeats the method and tool name in HTTP headers, which must agree with the body.
 */
final class Protocol {

	public const HANDSHAKE_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );
	public const STATELESS_VERSIONS = array( '2026-07-28' );

	public const PARSE_ERROR         = -32700;
	public const INVALID_REQUEST     = -32600;
	public const METHOD_NOT_FOUND    = -32601;
	public const INVALID_PARAMS      = -32602;
	public const SERVER_ERROR        = -32000;
	public const HEADER_MISMATCH     = -32020;
	public const UNSUPPORTED_VERSION = -32022;

	private const META_PREFIX = 'io.modelcontextprotocol/';

	/**
	 * Tool names from before the plugin was renamed in 0.4.0; clients set up earlier still call them.
	 */
	private const FORMER_PREFIX = 'wp-audit-reader-';

	/**
	 * Name, title and version of the server.
	 *
	 * @var array<string,string>
	 */
	private $info;

	/**
	 * Hint for the model on how to use the tools.
	 *
	 * @var string
	 */
	private $instructions;

	/**
	 * Tool definitions.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $tools;

	/**
	 * Runs a tool: receives its name and arguments, returns a tool result.
	 *
	 * @var callable(string,array<mixed>):array<string,mixed>
	 */
	private $run;

	/**
	 * Creates the server.
	 *
	 * @param array<string,string>           $info         Name, title and version of the server.
	 * @param string                         $instructions Hint for the model.
	 * @param array<int,array<string,mixed>> $tools        Tool definitions; the only callable tools.
	 * @param callable                       $run          Runs a listed tool: receives its name and arguments, returns its result.
	 */
	public function __construct( array $info, string $instructions, array $tools, callable $run ) {
		$this->info         = $info;
		$this->instructions = $instructions;
		$this->tools        = $tools;
		$this->run          = $run;
	}

	/**
	 * Answers a POST body.
	 *
	 * @param string                    $body    Request body.
	 * @param array<string,string|null> $headers Values of mcp-protocol-version, mcp-method and mcp-name; null when absent.
	 * @return array{status:int,body:array<string,mixed>|null} HTTP status and JSON body; a null body means no content.
	 */
	public function handle( string $body, array $headers = array() ): array {
		$message = json_decode( $body, true );

		if ( ! is_array( $message ) ) {
			return self::error( null, self::PARSE_ERROR, 'The request body is not a JSON object.', 400 );
		}

		if ( ! isset( $message['jsonrpc'] ) || '2.0' !== $message['jsonrpc'] ) {
			return self::error( null, self::INVALID_REQUEST, 'The request body is not a single JSON-RPC 2.0 message.', 400 );
		}

		$has_id = array_key_exists( 'id', $message );
		$id     = $message['id'] ?? null;

		if ( $has_id && ! is_string( $id ) && ! is_int( $id ) ) {
			return self::error( null, self::INVALID_REQUEST, 'The request id must be a string or an integer.', 400 );
		}

		if ( ! isset( $message['method'] ) ) {
			// A response to a request this server never sends: accepted and dropped, as the transport asks.
			return array_key_exists( 'result', $message ) || array_key_exists( 'error', $message )
				? self::accepted()
				: self::error( $id, self::INVALID_REQUEST, 'The method is missing.', 400 );
		}

		if ( ! is_string( $message['method'] ) ) {
			return self::error( $id, self::INVALID_REQUEST, 'The method must be a string.', 400 );
		}

		if ( ! $has_id ) {
			return self::accepted();
		}

		$params = $message['params'] ?? array();

		if ( ! is_array( $params ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'params must be an object.', 400 );
		}

		$headers = array_map(
			static function ( $value ) {
				return is_string( $value ) ? trim( $value, " \t" ) : null;
			},
			$headers + array(
				'mcp-protocol-version' => null,
				'mcp-method'           => null,
				'mcp-name'             => null,
			)
		);

		$meta = isset( $params['_meta'] ) && is_array( $params['_meta'] ) ? $params['_meta'] : array();

		if ( array_key_exists( self::META_PREFIX . 'protocolVersion', $meta ) ) {
			return $this->stateless( $id, $message['method'], $params, $meta, $headers );
		}

		return $this->handshake( $id, $message['method'], $params, $headers['mcp-protocol-version'] );
	}

	/**
	 * Serves a client of the revisions that open with "initialize".
	 *
	 * @param string|int   $id      Request id.
	 * @param string       $method  Method.
	 * @param array<mixed> $params  Parameters.
	 * @param string|null  $version Value of the MCP-Protocol-Version header.
	 * @return array{status:int,body:array<string,mixed>|null}
	 */
	private function handshake( $id, string $method, array $params, ?string $version ): array {
		if ( null !== $version && in_array( $version, self::STATELESS_VERSIONS, true ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'Requests of this protocol version must carry ' . self::META_PREFIX . 'protocolVersion in _meta.', 400 );
		}

		if ( 'initialize' === $method ) {
			$requested = $params['protocolVersion'] ?? null;

			return self::result(
				$id,
				array(
					'protocolVersion' => in_array( $requested, self::HANDSHAKE_VERSIONS, true ) ? $requested : self::HANDSHAKE_VERSIONS[0],
					'capabilities'    => self::capabilities(),
					'serverInfo'      => $this->info,
					'instructions'    => $this->instructions,
				)
			);
		}

		if ( null !== $version && ! in_array( $version, self::HANDSHAKE_VERSIONS, true ) ) {
			return self::unsupported( $id, $version, array_merge( self::STATELESS_VERSIONS, self::HANDSHAKE_VERSIONS ) );
		}

		switch ( $method ) {
			case 'ping':
				return self::result( $id, array() );
			case 'tools/list':
				return self::result( $id, array( 'tools' => $this->tools ) );
			case 'tools/call':
				return $this->call( $id, $params );
			default:
				return self::error( $id, self::METHOD_NOT_FOUND, 'Method not found.', 200 );
		}
	}

	/**
	 * Serves a client that sends its protocol version and capabilities with every request.
	 *
	 * @param string|int                $id      Request id.
	 * @param string                    $method  Method.
	 * @param array<mixed>              $params  Parameters.
	 * @param array<mixed>              $meta    The _meta object of the parameters.
	 * @param array<string,string|null> $headers Trimmed protocol headers.
	 * @return array{status:int,body:array<string,mixed>|null}
	 */
	private function stateless( $id, string $method, array $params, array $meta, array $headers ): array {
		$version = $meta[ self::META_PREFIX . 'protocolVersion' ];

		if ( ! is_string( $version ) || ! isset( $meta[ self::META_PREFIX . 'clientCapabilities' ] ) || ! is_array( $meta[ self::META_PREFIX . 'clientCapabilities' ] ) ) {
			return self::error( $id, self::INVALID_PARAMS, '_meta must carry ' . self::META_PREFIX . 'protocolVersion (string) and ' . self::META_PREFIX . 'clientCapabilities (object).', 400 );
		}

		if ( null !== $headers['mcp-protocol-version'] && $headers['mcp-protocol-version'] !== $version ) {
			return self::mismatch( $id, 'MCP-Protocol-Version' );
		}

		if ( ! in_array( $version, self::STATELESS_VERSIONS, true ) ) {
			return self::unsupported( $id, $version, self::STATELESS_VERSIONS );
		}

		if ( null === $headers['mcp-protocol-version'] ) {
			return self::mismatch( $id, 'MCP-Protocol-Version' );
		}

		if ( $headers['mcp-method'] !== $method ) {
			return self::mismatch( $id, 'Mcp-Method' );
		}

		if ( 'tools/call' === $method && is_string( $params['name'] ?? null ) && self::decode_header( $headers['mcp-name'] ) !== $params['name'] ) {
			return self::mismatch( $id, 'Mcp-Name' );
		}

		// Nothing is worth caching on the client: the list changes with a plugin update, and access can end at any time.
		$private = array(
			'ttlMs'      => 0,
			'cacheScope' => 'private',
		);

		switch ( $method ) {
			case 'server/discover':
				$answer = self::result(
					$id,
					array(
						'supportedVersions' => self::STATELESS_VERSIONS,
						'capabilities'      => self::capabilities(),
						'instructions'      => $this->instructions,
					) + $private
				);
				break;
			case 'tools/list':
				$answer = self::result( $id, array( 'tools' => $this->tools ) + $private );
				break;
			case 'tools/call':
				$answer = $this->call( $id, $params );
				break;
			default:
				return self::error( $id, self::METHOD_NOT_FOUND, 'Method not found.', 404 );
		}

		if ( isset( $answer['body']['result'] ) ) {
			$answer['body']['result'] = array( 'resultType' => 'complete' ) + (array) $answer['body']['result'] + array( '_meta' => array( self::META_PREFIX . 'serverInfo' => $this->info ) );
		}

		return $answer;
	}

	/**
	 * Runs one of the listed tools.
	 *
	 * @param string|int   $id     Request id.
	 * @param array<mixed> $params Parameters.
	 * @return array{status:int,body:array<string,mixed>|null}
	 */
	private function call( $id, array $params ): array {
		$name      = $params['name'] ?? null;
		$arguments = $params['arguments'] ?? array();

		if ( is_string( $name ) && 0 === strpos( $name, self::FORMER_PREFIX ) ) {
			$name = Abilities::NAMESPACE_SLUG . '-' . substr( $name, strlen( self::FORMER_PREFIX ) );
		}

		if ( ! is_string( $name ) || ! in_array( $name, array_column( $this->tools, 'name' ), true ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'Unknown tool.', 200 );
		}

		if ( ! is_array( $arguments ) ) {
			return self::error( $id, self::INVALID_PARAMS, 'arguments must be an object.', 200 );
		}

		return self::result( $id, call_user_func( $this->run, $name, $arguments ) );
	}

	/**
	 * What the server offers: tools, and no notification about changes of their list.
	 *
	 * @return array<string,object>
	 */
	private static function capabilities(): array {
		return array( 'tools' => new \stdClass() );
	}

	/**
	 * Value of a header that may be wrapped as =?base64?...?=; null when absent or malformed.
	 *
	 * @param string|null $value Header value.
	 */
	private static function decode_header( ?string $value ): ?string {
		if ( null === $value || 1 !== preg_match( '/^=\?base64\?(.*)\?=$/', $value, $match ) ) {
			return $value;
		}

		$decoded = base64_decode( $match[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- header encoding defined by the protocol.

		return false === $decoded ? null : $decoded;
	}

	/**
	 * A successful answer.
	 *
	 * @param string|int          $id     Request id.
	 * @param array<string,mixed> $result Result.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	private static function result( $id, array $result ): array {
		return array(
			'status' => 200,
			'body'   => array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => array() === $result ? new \stdClass() : $result,
			),
		);
	}

	/**
	 * The answer to a message that expects none.
	 *
	 * @return array{status:int,body:null}
	 */
	private static function accepted(): array {
		return array(
			'status' => 202,
			'body'   => null,
		);
	}

	/**
	 * A JSON-RPC error.
	 *
	 * @param string|int|null     $id      Request id; null when unknown.
	 * @param int                 $code    JSON-RPC code.
	 * @param string              $message Message without internal detail.
	 * @param int                 $status  HTTP status.
	 * @param array<string,mixed> $data    Data for the client.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	public static function error( $id, int $code, string $message, int $status, array $data = array() ): array {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);

		if ( array() !== $data ) {
			$error['data'] = $data;
		}

		return array(
			'status' => $status,
			'body'   => array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => $error,
			),
		);
	}

	/**
	 * A header that is missing or contradicts the body.
	 *
	 * @param string|int $id     Request id.
	 * @param string     $header Header name.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	private static function mismatch( $id, string $header ): array {
		return self::error( $id, self::HEADER_MISMATCH, 'The ' . $header . ' header is missing or does not match the request body.', 400 );
	}

	/**
	 * A protocol version this server does not speak.
	 *
	 * @param string|int $id        Request id.
	 * @param string     $requested Requested version.
	 * @param string[]   $supported Versions on offer.
	 * @return array{status:int,body:array<string,mixed>}
	 */
	private static function unsupported( $id, string $requested, array $supported ): array {
		return self::error(
			$id,
			self::UNSUPPORTED_VERSION,
			'Unsupported protocol version.',
			400,
			array(
				'supported' => $supported,
				'requested' => substr( $requested, 0, 32 ),
			)
		);
	}
}
