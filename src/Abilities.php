<?php
/**
 * Registration of audit services as abilities.
 *
 * @package WpAuditReader
 */

namespace WpAuditReader;

use WpAuditReader\Services\ConfigurationService;
use WpAuditReader\Services\ContentScanService;
use WpAuditReader\Services\CoreIntegrityService;
use WpAuditReader\Services\CronService;
use WpAuditReader\Services\DatabaseService;
use WpAuditReader\Services\DebugLogService;
use WpAuditReader\Services\EnvironmentService;
use WpAuditReader\Services\PluginIntegrityService;
use WpAuditReader\Services\PluginsThemesService;
use WpAuditReader\Services\SelfCheckService;
use WpAuditReader\Services\Service;
use WpAuditReader\Services\SuspiciousFilesService;
use WpAuditReader\Services\UsersAccessService;

/**
 * Exposes a fixed list of read-only abilities and nothing else.
 */
final class Abilities {

	public const NAMESPACE_SLUG = 'wp-audit-reader';
	public const CATEGORY       = 'wp-audit-reader';
	public const REST_NAMESPACE = 'audit-reader';
	public const REST_ROUTE     = 'mcp';

	/**
	 * The fixed list of services. Adding a service here is the only way to expose it.
	 *
	 * @return Service[]
	 */
	public static function services(): array {
		return array(
			new SelfCheckService(),
			new EnvironmentService(),
			new PluginsThemesService(),
			new CoreIntegrityService(),
			new PluginIntegrityService(),
			new SuspiciousFilesService(),
			new ContentScanService(),
			new UsersAccessService(),
			new ConfigurationService(),
			new CronService(),
			new DatabaseService(),
			new DebugLogService(),
		);
	}

	/**
	 * Ability names of the fixed list.
	 *
	 * @return string[]
	 */
	public static function ability_names(): array {
		return array_map(
			static function ( Service $service ): string {
				return self::NAMESPACE_SLUG . '/' . $service->name();
			},
			self::services()
		);
	}

	/**
	 * Registers the hooks. Called only when the Abilities API is present.
	 */
	public static function hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/**
	 * Registers the ability category.
	 */
	public static function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Site audit (read-only)', 'wp-audit-reader' ),
				'description' => __( 'Read-only audit of the WordPress installation.', 'wp-audit-reader' ),
			)
		);
	}

	/**
	 * Registers one ability per service. They are not offered to other MCP servers on the site; the plugin serves
	 * them itself, behind its own access guard.
	 */
	public static function register_abilities(): void {
		foreach ( self::services() as $service ) {
			wp_register_ability(
				strtolower( self::NAMESPACE_SLUG . '/' . $service->name() ),
				array(
					'label'               => self::label( $service ),
					'description'         => $service->description(),
					'category'            => self::CATEGORY,
					'input_schema'        => $service->input_schema(),
					'output_schema'       => Schemas::output( Schemas::load( $service->data_schema() ) ),
					'execute_callback'    => static function ( $input = null ) use ( $service ) {
						return self::execute( $service, is_array( $input ) ? $input : array() );
					},
					'permission_callback' => static function () {
						return ( new AccessGuard() )->check( false );
					},
					'meta'                => array(
						'show_in_rest' => false,
						'mcp'          => array( 'public' => false ),
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		}
	}

	/**
	 * Human readable name of a service.
	 *
	 * @param Service $service Service.
	 */
	public static function label( Service $service ): string {
		return ucwords( str_replace( '-', ' ', $service->name() ) );
	}

	/**
	 * Runs a service and wraps the result in the envelope; failures become a generic error without details.
	 *
	 * @param Service             $service Service.
	 * @param array<string,mixed> $input   Input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function execute( Service $service, array $input ) {
		$started = microtime( true );

		try {
			$result   = $service->run( $input );
			$response = Envelope::for_site()->build( $result['data'], $result['findings'], $result['warnings'], $result['next_cursor'] );
			QueryLog::record( $service->name(), 'ok', (int) round( ( microtime( true ) - $started ) * 1000 ) );

			return $response;
		} catch ( \Throwable $e ) {
			QueryLog::record( $service->name(), 'service_failed', (int) round( ( microtime( true ) - $started ) * 1000 ) );

			return new \WP_Error( 'audit_reader_service_failed', __( 'The audit service failed.', 'wp-audit-reader' ), array( 'status' => 500 ) );
		}
	}
}
