<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\LabelKind;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Check\BulkChecks;
use Hypertyr\Check\CheckService;

final class MediaLibrary {

	public const COLUMN = 'hypertyr';

	private const LABEL_ACTION = 'hypertyr_label_';

	public static function register(): void {
		add_filter( 'manage_media_columns', array( self::class, 'columns' ) );
		add_action( 'manage_media_custom_column', array( self::class, 'column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( self::class, 'fields' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( self::class, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( self::class, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'bulk_notice' ) );
	}

	/**
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		$columns[ self::COLUMN ] = __( 'Label & Result', 'hypertyr' );
		return $columns;
	}

	public static function column( string $column, int $attachment_id ): void {
		if ( self::COLUMN !== $column || ! current_user_can( 'edit_post', $attachment_id ) || ! AttachmentState::is_labellable( $attachment_id ) ) {
			return;
		}
		echo wp_kses_post( Chips::for_attachment( $attachment_id ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $fields
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields( array $fields, \WP_Post $post ): array {
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! AttachmentState::is_labellable( $post->ID ) ) {
			return $fields;
		}
		$fields['hypertyr'] = array(
			'label' => __( 'hypertyr', 'hypertyr' ),
			'input' => 'html',
			'html'  => '<div class="hypertyr-attachment hypertyr-root" data-attachment-id="' . esc_attr( (string) $post->ID ) . '">' . wp_kses_post( Chips::for_attachment( $post->ID ) ) . '</div>',
		);
		return $fields;
	}

	/**
	 * @param array<string, string|array<string, string>> $actions
	 * @return array<string, string|array<string, string>>
	 */
	public static function bulk_actions( array $actions ): array {
		$group         = __( 'hypertyr', 'hypertyr' );
		$group_actions = array();
		foreach ( LabelKind::cases() as $kind ) {
			$group_actions[ self::LABEL_ACTION . $kind->value ] = sprintf(
				/* translators:because word order varies, %s holds a Label name */
				__( 'Label as %s', 'hypertyr' ),
				$kind->title()
			);
		}
		$group_actions['hypertyr_remove_label'] = __( 'Remove Label', 'hypertyr' );
		if ( self::can_use( 'tests' ) ) {
			$group_actions['hypertyr_test'] = __( 'Run Check', 'hypertyr' );
		}
		if ( self::can_use( 'extended_cert' ) ) {
			$group_actions['hypertyr_pdf'] = __( 'Download EU AI Act PDF', 'hypertyr' );
		}
		$actions[ $group ] = $group_actions;
		return $actions;
	}

	/**
	 * @param array<int, int|string> $ids
	 */
	public static function handle_bulk( string $redirect, string $action, array $ids ): string {
		// WordPress verifies the bulk-media nonce before invoking handle_bulk_actions-upload.
		if ( ! str_starts_with( $action, 'hypertyr_' ) || ! current_user_can( 'upload_files' ) ) {
			return $redirect;
		}
		$features = array(
			'hypertyr_test' => 'tests',
			'hypertyr_pdf'  => 'extended_cert',
		);
		if ( isset( $features[ $action ] ) && ! self::can_use( $features[ $action ] ) ) {
			return $redirect;
		}
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) && AttachmentState::is_labellable( $id ) ) );
		if ( 'hypertyr_pdf' === $action ) {
			return PdfDownload::url( $ids );
		}
		if ( 'hypertyr_test' === $action ) {
			$publish = ! isset( $_REQUEST['hypertyr_publish_certificate'] ) || '1' === $_REQUEST['hypertyr_publish_certificate']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$plan    = BulkChecks::create()->queue( $ids, $publish );
			return add_query_arg(
				array(
					'hypertyr_queued'  => $plan['queued'],
					'hypertyr_skipped' => $plan['skipped'],
				),
				$redirect
			);
		}
		$kind   = str_starts_with( $action, self::LABEL_ACTION ) ? LabelKind::tryFrom( substr( $action, strlen( self::LABEL_ACTION ) ) ) : null;
		$queued = match ( true ) {
			'hypertyr_remove_label' === $action => Jobs::queue_removals( $ids ),
			null !== $kind => Jobs::queue_labels( $ids, $kind, owner_relabel: true ),
			default => null,
		};
		return null === $queued ? $redirect : add_query_arg( 'hypertyr_queued', $queued, $redirect );
	}

	private static function can_use( string $feature ): bool {
		return Connection::effective_account()->can( $feature ) && current_user_can( CheckService::capability() );
	}

	public static function bulk_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}
		$raw     = Jobs::pending_bulk();
		$pending = array(
			'labels' => is_int( $raw['labels'] ?? null ) ? $raw['labels'] : 0,
			'tests'  => is_int( $raw['tests'] ?? null ) ? $raw['tests'] : 0,
		);
		if ( 0 === $pending['labels'] + $pending['tests'] && ! isset( $_GET['hypertyr_queued'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		echo '<div class="notice notice-info hypertyr-bulk-notice" data-labels="' . esc_attr( (string) $pending['labels'] ) . '" data-tests="' . esc_attr( (string) $pending['tests'] ) . '"><p>';
		echo esc_html( self::progress_text( $pending ) );
		echo '</p>';
		$skipped = isset( $_GET['hypertyr_skipped'] ) && is_scalar( $_GET['hypertyr_skipped'] ) ? absint( $_GET['hypertyr_skipped'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $skipped > 0 ) {
			echo '<p>' . esc_html( self::skipped_text( $skipped ) ) . '</p>';
		}
		echo '</div>';
	}

	public static function skipped_text( int $skipped ): string {
		return sprintf(
			/* translators:because word order varies, %d holds the count of unchecked images */
			_n(
				'%d image has no Label and Inspection suggests none, so it was not checked. The image needs a Label first.',
				'%d images have no Label and Inspection suggests none, so they were not checked. These images need a Label first.',
				$skipped,
				'hypertyr'
			),
			$skipped
		);
	}

	/**
	 * @param array{labels: int, tests: int} $pending
	 */
	public static function progress_text( array $pending ): string {
		if ( 0 === $pending['labels'] + $pending['tests'] ) {
			return __( 'The queued work is done.', 'hypertyr' );
		}
		return sprintf(
			/* translators: locales reorder %1$d Labels and %2$d Checks because grammar differs */
			__( 'The queue is still running. %1$d Labels and %2$d Checks are waiting.', 'hypertyr' ),
			$pending['labels'],
			$pending['tests']
		);
	}
}
