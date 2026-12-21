<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Api\ApiError;
use Hypertyr\Check\CheckService;
use Hypertyr\Connection\Connection;

final class PdfDownload {

	public const ACTION = 'hypertyr_eu_ai_act_pdf';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	/**
	 * @param array<int, int> $attachment_ids
	 */
	public static function url( array $attachment_ids = array() ): string {
		$args = array( '_wpnonce' => wp_create_nonce( self::ACTION ) );
		if ( $attachment_ids ) {
			$args['ids'] = implode( ',', $attachment_ids );
		}
		return add_query_arg( $args, admin_url( 'admin-post.php?action=' . self::ACTION ) );
	}

	public static function download(): void {
		check_admin_referer( self::ACTION );
		$raw = isset( $_GET['ids'] ) && is_string( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '';
		$ids = array_filter( array_map( 'absint', explode( ',', $raw ) ) );
		$ids = array_values( array_filter( $ids, static fn ( int $id ): bool => 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) );
		if ( ! $ids || ! current_user_can( 'upload_files' ) || ! Connection::effective_account()->can( 'extended_cert' ) || ! current_user_can( CheckService::capability() ) ) {
			wp_die( esc_html__( 'The current user may not export these Checks.', 'hypertyr' ), 403 );
		}
		try {
			$pdf = CheckService::create()->eu_ai_act_pdf( $ids );
		} catch ( ApiError $error ) {
			wp_die( esc_html( $error->user_message() ), esc_html__( 'EU AI Act PDF', 'hypertyr' ), array( 'back_link' => true ) );
		}
		if ( ! str_starts_with( $pdf, '%PDF-' ) ) {
			wp_die( esc_html__( 'The service returned an invalid PDF document.', 'hypertyr' ), esc_html__( 'EU AI Act PDF', 'hypertyr' ), array( 'back_link' => true ) );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="hypertyr-eu-ai-act-' . gmdate( 'Y-m-d' ) . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
