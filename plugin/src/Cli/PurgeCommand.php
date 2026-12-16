<?php

declare(strict_types=1);

namespace Hypertyr\Cli;

use Hypertyr\Lifecycle\LocalPurge;

final class PurgeCommand {

	public const COMMAND = 'hypertyr purge';

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
			return;
		}
		self::wp_cli(
			'add_command',
			self::COMMAND,
			self::class,
			array(
				'shortdesc' => 'Preview or purge local hypertyr data for the current site or network.',
				'synopsis'  => self::synopsis(),
			)
		);
	}

	/**
	 * @param array<int, string>   $args
	 * @param array<string, mixed> $assoc_args
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );
		$result = self::handle( $assoc_args );
		if ( ! $result['ok'] ) {
			self::wp_cli( 'error', $result['message'] );
			return;
		}
		self::emit_payload( $result, self::format_of( $assoc_args ) );
		if ( 'execute' === $result['mode'] ) {
			self::wp_cli( 'success', $result['message'] );
			return;
		}
		self::wp_cli( 'line', $result['message'] );
	}

	/**
	 * @param array<string, mixed> $assoc_args
	 * @return array{ok: bool, mode: string, network: bool, sites: list<array<string, mixed>>, message: string}
	 */
	public static function handle( array $assoc_args ): array {
		$network = self::flag( $assoc_args, 'network' );
		$execute = self::flag( $assoc_args, 'execute' );
		$preview = self::flag( $assoc_args, 'preview' ) || self::flag( $assoc_args, 'dry-run' );
		$yes     = self::flag( $assoc_args, 'yes' );

		$auth_error = self::authorization_error( $network );
		if ( null !== $auth_error ) {
			return self::error_result( $network, $auth_error );
		}
		if ( $execute && $preview ) {
			return self::error_result( $network, 'Cannot combine --execute with --preview or --dry-run.' );
		}
		if ( $execute && ! $yes ) {
			return self::error_result( $network, 'Local purge requires both --execute and --yes after reviewing the preview.' );
		}
		if ( ! $execute ) {
			return self::preview_result( $network );
		}
		return self::execute_result( $network );
	}

	/**
	 * @param array<string, mixed> $site
	 * @return list<string>
	 */
	public static function summary_lines( array $site, string $mode ): array {
		$remove     = is_array( $site['remove'] ?? null ) ? $site['remove'] : array();
		$site_id    = is_int( $site['site_id'] ?? null ) ? $site['site_id'] : 0;
		$site_url   = is_string( $site['site_url'] ?? null ) ? $site['site_url'] : '';
		$options    = is_array( $remove['options'] ?? null ) ? count( $remove['options'] ) : 0;
		$cron_hooks = is_array( $remove['cron_hooks'] ?? null ) ? count( $remove['cron_hooks'] ) : 0;
		return array(
			sprintf( '[%s] Site %d (%s)', strtoupper( $mode ), $site_id, $site_url ),
			sprintf( '  Post meta rows: %d (labelled attachments: %d)', self::int_field( $remove, 'post_meta_rows' ), self::int_field( $remove, 'labelled_attachments' ) ),
			sprintf( '  Download copy files: %d (attachment metadata entries: %d)', self::int_field( $remove, 'download_copy_files' ), self::int_field( $remove, 'attachment_meta_entries' ) ),
			sprintf( '  Options: %d | Transients: %d | Locks: %d | User meta rows: %d', $options, self::int_field( $remove, 'transients' ), self::int_field( $remove, 'locks' ), self::int_field( $remove, 'user_meta_rows' ) ),
			sprintf( '  Cron hooks: %d | Action Scheduler jobs: %d | Event queue rows: %d', $cron_hooks, self::int_field( $remove, 'action_scheduler' ), self::int_field( $remove, 'event_queue_rows' ) ),
			'  Preserved: original media files, core attachment metadata, foreign plugin data, other multisite tenants.',
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function synopsis(): array {
		return array(
			array(
				'type'        => 'flag',
				'name'        => 'preview',
				'description' => 'Show a read-only preview without deleting local data.',
				'optional'    => true,
			),
			array(
				'type'        => 'flag',
				'name'        => 'dry-run',
				'description' => 'Alias for preview mode.',
				'optional'    => true,
			),
			array(
				'type'        => 'flag',
				'name'        => 'execute',
				'description' => 'Purge local hypertyr data when combined with yes confirmation.',
				'optional'    => true,
			),
			array(
				'type'        => 'flag',
				'name'        => 'yes',
				'description' => 'Confirm destructive local purge.',
				'optional'    => true,
			),
			array(
				'type'        => 'flag',
				'name'        => 'network',
				'description' => 'Target every site in a multisite network. Requires manage_network_options.',
				'optional'    => true,
			),
			array(
				'type'        => 'assoc',
				'name'        => 'format',
				'description' => 'Render output as table or json.',
				'optional'    => true,
				'default'     => 'table',
				'options'     => array( 'table', 'json' ),
			),
		);
	}

	/**
	 * @return array{ok: bool, mode: string, network: bool, sites: list<array<string, mixed>>, message: string}
	 */
	private static function preview_result( bool $network ): array {
		return array(
			'ok'      => true,
			'mode'    => 'preview',
			'network' => $network,
			'sites'   => $network ? LocalPurge::preview_network() : array( LocalPurge::preview_site() ),
			'message' => 'Preview only. No local data was changed. Re-run with --execute --yes to purge local hypertyr data.',
		);
	}

	/**
	 * @return array{ok: bool, mode: string, network: bool, sites: list<array<string, mixed>>, message: string}
	 */
	private static function execute_result( bool $network ): array {
		return array(
			'ok'      => true,
			'mode'    => 'execute',
			'network' => $network,
			'sites'   => $network ? LocalPurge::purge_network() : array( LocalPurge::purge_site() ),
			'message' => 'Local hypertyr data purged. Original media files, core attachment metadata, and unrelated plugin data were preserved.',
		);
	}

	private static function authorization_error( bool $network ): ?string {
		if ( LocalPurge::is_authorized( $network ) ) {
			return null;
		}
		$capability = LocalPurge::required_capability( $network );
		if ( get_current_user_id() <= 0 ) {
			return sprintf( 'Owner authorization required. Re-run with --user=<owner> for an account with %s.', $capability );
		}
		return sprintf( 'Owner authorization denied. The current user lacks %s.', $capability );
	}

	/**
	 * @return array{ok: bool, mode: string, network: bool, sites: list<array<string, mixed>>, message: string}
	 */
	private static function error_result( bool $network, string $message ): array {
		return array(
			'ok'      => false,
			'mode'    => 'error',
			'network' => $network,
			'sites'   => array(),
			'message' => $message,
		);
	}

	/**
	 * @param array<string, mixed> $assoc_args
	 */
	private static function flag( array $assoc_args, string $name ): bool {
		if ( ! array_key_exists( $name, $assoc_args ) ) {
			return false;
		}
		$value = $assoc_args[ $name ];
		return false !== $value && '0' !== $value && 'false' !== $value && '' !== $value;
	}

	/**
	 * @param array<string, mixed> $assoc_args
	 */
	private static function format_of( array $assoc_args ): string {
		$raw = $assoc_args['format'] ?? 'table';
		return is_string( $raw ) && 'json' === strtolower( $raw ) ? 'json' : 'table';
	}

	/**
	 * @param array{ok: bool, mode: string, network: bool, sites: list<array<string, mixed>>, message: string} $result
	 */
	private static function emit_payload( array $result, string $format ): void {
		if ( 'json' === $format ) {
			$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( is_string( $json ) ) {
				self::wp_cli( 'line', $json );
			}
			return;
		}
		foreach ( $result['sites'] as $site ) {
			self::emit_lines( self::summary_lines( $site, $result['mode'] ) );
		}
	}

	/**
	 * @param list<string> $lines
	 */
	private static function emit_lines( array $lines ): void {
		foreach ( $lines as $line ) {
			self::wp_cli( 'line', $line );
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function int_field( array $data, string $key ): int {
		$value = $data[ $key ] ?? 0;
		return is_int( $value ) ? $value : 0;
	}

	private static function wp_cli( string $method, mixed ...$args ): void {
		$callable = array( 'WP_CLI', $method );
		if ( is_callable( $callable ) ) {
			$callable( ...$args );
		}
	}
}
