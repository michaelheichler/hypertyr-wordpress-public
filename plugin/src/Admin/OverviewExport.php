<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Check\CheckStatus;
use Hypertyr\Check\ResultTier;
use Hypertyr\Media\AttachmentState;

final class OverviewExport {

	public const ACTION   = 'hypertyr_disclosure_csv';
	public const BATCH    = 500;
	public const MAX_ROWS = 5000;
	// CSV_ESCAPE keeps the backslash because PHP 8.4 logs a deprecation when callers omit it.
	private const CSV_ESCAPE = '\\';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public static function download(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'The current user may not export the disclosure overview.', 'hypertyr' ), 403 );
		}
		$csv = self::build_csv();
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="hypertyr-disclosure-overview-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'Content-Length: ' . strlen( $csv ) );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function build_csv(): string {
		$handle = fopen( 'php://temp/maxmemory:2097152', 'r+' );
		if ( false === $handle ) {
			return '';
		}
		self::write_row(
			$handle,
			array(
				'attachment_id',
				'title',
				'mime_type',
				'disclosure_status',
				'label_kind',
				'checked',
				'result_tier',
				'certificate_id',
				'labelled_at_utc',
				'url',
			)
		);

		$written = 0;
		$paged   = 1;
		while ( $written < self::MAX_ROWS ) {
			$ids = self::page_ids( $paged, self::BATCH );
			if ( array() === $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( ! current_user_can( 'edit_post', $id ) ) {
					continue;
				}
				self::write_row( $handle, self::row( $id ) );
				++$written;
				if ( self::MAX_ROWS === $written ) {
					break;
				}
			}
			if ( count( $ids ) < self::BATCH ) {
				break;
			}
			++$paged;
		}

		rewind( $handle );
		// Because Excel reads a CSV as UTF-8 only when it starts with a BOM.
		return "\xEF\xBB\xBF" . (string) stream_get_contents( $handle );
	}

	/**
	 * @param resource     $handle
	 * @param list<string> $row
	 */
	private static function write_row( $handle, array $row ): void {
		fputcsv( $handle, $row, ',', '"', self::CSV_ESCAPE );
	}

	/**
	 * @return list<int>
	 */
	private static function page_ids( int $paged, int $per_page ): array {
		$query = new \WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => AttachmentState::MIMES,
				'posts_per_page'         => $per_page,
				'paged'                  => $paged,
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		return array_values( array_map( static fn ( \WP_Post|int $post ): int => $post instanceof \WP_Post ? $post->ID : $post, $query->posts ?? array() ) );
	}

	/**
	 * @return list<string>
	 */
	private static function row( int $id ): array {
		$state   = AttachmentState::label_state( $id );
		$test    = AttachmentState::test( $id );
		$status  = CheckStatus::of( $test );
		$checked = CheckStatus::Complete === $status && empty( $test['stale'] );
		$tier    = $checked ? ( ResultTier::of( $test )->value ?? '' ) : '';
		$cert_id = $checked && is_string( $test['certificate_id'] ?? null ) ? $test['certificate_id'] : '';
		return array(
			(string) $id,
			self::csv_cell( (string) get_the_title( $id ) ),
			self::csv_cell( (string) get_post_mime_type( $id ) ),
			null !== $state ? 'labelled' : 'unlabelled',
			null !== $state ? $state->kind->value : '',
			$checked ? 'yes' : 'no',
			$tier,
			self::csv_cell( $cert_id ),
			null !== $state && $state->applied_at > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $state->applied_at ) : '',
			self::csv_cell( (string) wp_get_attachment_url( $id ) ),
		);
	}

	// Prefix formula triggers because spreadsheets execute unescaped cells.
	public static function csv_cell( string $value ): string {
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
