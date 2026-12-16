<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Rights;
use Hypertyr\Check\Certificates;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\C2paEmbedder;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelState;
use Hypertyr\Label\Placement;
use Hypertyr\Label\SizeSigner;
use Hypertyr\Label\WatermarkEmbedder;
use Hypertyr\Support\LocalFiles;

final class DownloadSigner {

	private readonly bool $optout;
	private readonly bool $checked;
	private readonly WatermarkEmbedder $embedder;
	public readonly ?string $certificate;
	private bool $certificate_refused = false;

	public function __construct( private readonly int $id, private readonly LabelState $state, private readonly CopySigning $run, private readonly ?PaidDownloads $staged = null ) {
		$this->optout      = (bool) Rights::ensure( $id )['ai_training_optout'];
		$this->checked     = Placement::from_array( $state->placement )->is_checked();
		$this->certificate = $this->checked ? ( Certificates::active_id( $id ) ?? Certificates::linked_id( $id ) ) : null;
		$this->embedder    = new WatermarkEmbedder( $id, $state->kind, $this->optout );
	}

	public function sign( string $path, string $role ): void {
		if ( null === $this->staged ) {
			PendingCredentials::flush( $this->id, $path );
		}
		$active   = $this->staged?->active( $path ) ?? IssuedCredentials::signed_download( $this->id, $path );
		$had_mark = isset( $active[ IssuedCredentials::KIND_MARK ] );
		$marked   = $had_mark || $this->mark( $path, $role );
		if ( $marked && ! $had_mark ) {
			$active = array();
		}
		if ( ! $this->certificate_refused && ! $this->signed( $active, $marked ) ) {
			$this->sign_manifest( $path, $role, $marked );
		}
	}

	public function sign_sizes(): void {
		if ( ! $this->certificate_refused && $this->run->may_transfer() ) {
			SizeSigner::sign_generated_sizes( $this->id, $this->state, $this->certificate );
		}
	}

	/**
	 * @param array<string, string> $active
	 */
	private function signed( array $active, bool $marked ): bool {
		if ( $this->checked ) {
			$issued = $active[ IssuedCredentials::KIND_CERT ] ?? '';
			return null === $this->certificate || $this->certificate === $issued;
		}
		return $marked || isset( $active[ IssuedCredentials::KIND_DECLARATION ] );
	}

	private function sign_manifest( string $path, string $role, bool $marked ): void {
		$signed = $this->run->may_transfer() ? $this->issue( $path, $marked ) : null;
		if ( null === $signed ) {
			return;
		}
		$raw_id = $signed['certificate_id'] ?? $signed['declaration_id'] ?? '';
		$id     = is_string( $raw_id ) ? $raw_id : '';
		if ( '' !== $id ) {
			$this->record(
				$path,
				$role,
				array(
					'kind'             => $this->checked ? IssuedCredentials::KIND_CERT : IssuedCredentials::KIND_DECLARATION,
					'id'               => $id,
					'signed_file_hash' => is_string( $signed['signed_file_hash'] ?? null ) ? $signed['signed_file_hash'] : '',
					'signed_at'        => is_string( $signed['signed_at'] ?? null ) ? $signed['signed_at'] : '',
				)
			);
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function issue( string $path, bool $marked ): ?array {
		try {
			return $this->checked ? $this->certify( $path, $marked ) : C2paEmbedder::sign_and_embed( $this->id, $path, $this->state->kind, $this->optout, true );
		} catch ( ApiError $error ) {
			if ( null !== $this->staged ) {
				if ( $this->staged->requires_certificate() ) {
					throw $error;
				}
				$this->certificate_refused = true;
				if ( ! $error->is_transient() ) {
					return null;
				}
			}
			$this->run->defer( $error->user_message(), $error->retry_after );
			return null;
		}
	}

	private function mark( string $path, string $role ): bool {
		$before = (string) hash_file( 'sha256', $path );
		try {
			$mark = $this->embedder->apply( $path, new CopyGuard( $this->run, $path, $before ) );
		} catch ( ApiError $error ) {
			$this->run->defer( $error->user_message(), $error->retry_after );
			return false;
		}
		if ( null === $mark ) {
			return false;
		}
		$this->record(
			$path,
			$role,
			array(
				'kind'             => IssuedCredentials::KIND_MARK,
				'id'               => $mark->mark_id,
				'scheme'           => $mark->scheme,
				'signed_file_hash' => (string) hash_file( 'sha256', $path ),
			)
		);
		return true;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function certify( string $path, bool $marked ): ?array {
		if ( null === $this->certificate || '' === $this->certificate ) {
			return null;
		}
		if ( ! $marked ) {
			return C2paEmbedder::sign_and_embed_certificate( $this->id, $this->certificate, $path, $this->optout, true, $this->staged );
		}
		$before = (string) hash_file( 'sha256', $path );
		$stage  = ImageFiles::temp_for( $path );
		try {
			$signed = copy( $path, $stage ) && C2paEmbedder::strip_existing_c2pa( $stage ) ? C2paEmbedder::sign_and_embed_certificate( $this->id, $this->certificate, $stage, $this->optout, true, $this->staged ) : null;
			$this->run->assert_unchanged( $path, $before );
			return null !== $signed && LocalFiles::replace( $stage, $path ) ? $signed : null;
		} finally {
			if ( is_file( $stage ) ) {
				wp_delete_file( $stage );
			}
		}
	}

	// Because a busy write lock must not cost the copy its credential, the record waits for the retry.
	/**
	 * @param array<string, mixed> $entry
	 */
	private function record( string $path, string $role, array $entry ): void {
		$download_name          = basename( $path );
		$entry['download_name'] = $download_name;
		$entry['file_role']     = $role;
		$hash                   = is_string( $entry['signed_file_hash'] ?? null ) ? $entry['signed_file_hash'] : '';
		$this->run->assert_unchanged( $path, $hash );
		if ( null !== $this->staged ) {
			$this->staged->collect( $entry );
			return;
		}
		try {
			if ( PendingCredentials::holds( $this->id, $download_name ) ) {
				throw AttachmentWrite::busy();
			}
			PendingCredentials::store( $this->id, $entry );
		} catch ( LabelError $error ) {
			$this->keep( $entry, $error );
		}
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	private function keep( array $entry, LabelError $error ): void {
		if ( AttachmentWrite::BUSY !== $error->reason ) {
			throw $error;
		}
		PendingCredentials::add( $this->id, $entry );
		$this->run->defer( $error->getMessage(), 0 );
	}
}
