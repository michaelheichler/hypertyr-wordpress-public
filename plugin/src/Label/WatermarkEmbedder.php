<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Response;
use Hypertyr\Connection\Connection;
use Hypertyr\Media\ImageFiles;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\CopyGuard;
use Hypertyr\Support\LocalFiles;
use Hypertyr\Support\Settings;

// Watermark only download copies because WordPress originals stay untouched.
final class WatermarkEmbedder {

	public function __construct( private readonly int $attachment_id, private readonly LabelKind $kind, private readonly bool $training_mining_prohibited ) {}

	// Because the guard closes the D20 window and rejects stale replies, it runs before each site check, transfer and install.
	public function apply( string $target_path, CopyGuard $guard ): ?WatermarkResult {
		if ( ! $this->enabled() || ! is_file( $target_path ) || ! is_readable( $target_path ) ) {
			return null;
		}
		$att_hash = $this->attachment_hash( $target_path );
		try {
			if ( '' === $att_hash || ! $guard->before_site_check() || ! Connection::refresh()->allows( 'watermark' ) || ! $guard->before_transfer() ) {
				return null;
			}
			$response = Connection::client()->watermark_download(
				$target_path,
				array(
					'label_kind'      => $this->kind->value,
					'attachment_hash' => $att_hash,
					'training_mining' => $this->training_mining_prohibited ? 'prohibited' : '',
				)
			);
		} catch ( ApiError $error ) {
			if ( $error->is_transient() ) {
				throw $error;
			}
			return null;
		}
		return self::install_mark( $target_path, $response, $guard );
	}

	private function attachment_hash( string $target_path ): string {
		$original = ImageFiles::attached( $this->attachment_id );
		$hash     = hash_file( 'sha256', '' !== $original && is_file( $original ) ? $original : $target_path );
		return is_string( $hash ) && 64 === strlen( $hash ) ? $hash : '';
	}

	private static function install_mark( string $target_path, Response $response, CopyGuard $guard ): ?WatermarkResult {
		$mark_id = sanitize_text_field( $response->header( 'x-hypertyr-mark-id' ) );
		if ( '' === $response->body || '' === $mark_id ) {
			return null;
		}
		$guard->before_install();
		$temp = ImageFiles::temp_for( $target_path );
		try {
			if ( ! LocalFiles::write( $temp, $response->body ) || ! is_file( $target_path ) || ! LocalFiles::replace( $temp, $target_path ) ) {
				return null;
			}
			return WatermarkResult::applied( $mark_id, sanitize_key( $response->header( 'x-hypertyr-watermark-scheme' ) ) );
		} finally {
			if ( is_file( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}

	private function enabled(): bool {
		return Settings::get( 'invisible_mark' )
			&& Settings::get( 'signed_c2pa_declaration' )
			&& Connection::effective_account()->allows( 'watermark' )
			&& ( LabelKind::HumanGenerated !== $this->kind || ! AttachmentState::provenance( $this->attachment_id )->has_ai_signal() );
	}
}
