<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\FileBinding;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\C2paEmbedder;
use Hypertyr\Label\Compositor;
use Hypertyr\Label\CopyChanged;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelPublication;
use Hypertyr\Label\LabelState;
use Hypertyr\Label\Placement;
use Hypertyr\Protect\PrivateCopies;
use Hypertyr\Support\ImageWorkspace;

/** @phpstan-import-type Snapshot from AttachmentWrite */
final class PaidDownloads {

	/** @var list<array<string, mixed>> */
	private array $entries = array();
	/** @var list<string> */
	private array $withdraw = array();
	/** @var array<string, string> */
	private array $hashes = array();
	/** @var array<string, string> */
	private array $installed = array();
	/** @var array<string, string> */
	private array $sources = array();
	/** @var array<int|string, mixed>|null */
	private ?array $validation = null;

	/**
	 * @param array<string, ?string> $names
	 * @param array<string, ?string> $previous
	 */
	private function __construct(
		private readonly int $id,
		public readonly array $names,
		private readonly array $previous,
		private readonly string $directory,
		private readonly string $destination
	) {}

	/**
	 * @template T
	 * @param Snapshot $snapshot
	 * @param callable(callable(): void, ?self): T $write
	 * @return T
	 */
	public static function publish( int $id, array $snapshot, ?LabelState $state, DownloadPlan $plan, ?Compositor $compositor, callable $write ): mixed {
		if ( ! $plan->copies || null === $state || ! Placement::from_array( $state->placement )->is_checked() || null === ( $snapshot['certificate'] ?? Certificates::linked_id( $id ) ) ) {
			return AttachmentWrite::locked( $id, static fn ( callable $guard ) => $write( $guard, null ) );
		}
		$compositor ??= Compositor::create();
		$batch        = AttachmentWrite::locked(
			$id,
			static function ( callable $guard ) use ( $id, $snapshot, $state, $plan, $compositor ): self {
				AttachmentWrite::validate( $id, $snapshot, $snapshot['check'] );
				$previous  = DownloadRendition::paths( $id );
				$workspace = ImageWorkspace::directory() ?? throw AttachmentWrite::busy();
				$names     = DownloadRendition::stage( $id, $state, $plan, $guard, Authorship::burned_credit( $id ), $compositor, $workspace );
				$directory = PrivateCopies::directory( $id, $names, dirname( $snapshot['binding']['served_path'] ) );
				return new self( $id, $names, $previous, $workspace, $directory );
			}
		);
		try {
			CopySigning::run(
				$id,
				$batch->names,
				static function ( CopySigning $run ) use ( $batch, $state, $snapshot, $plan, $compositor, $write, &$result ): void {
					$signer = new DownloadSigner( $run->id, $state, $run, $batch );
					DownloadRendition::sign_each( $signer, $batch->directory, $batch->names );
					$batch->verify( $signer->certificate, $run );
					$compositor->preflight( Placement::from_array( $state->placement ), null !== $plan->qr );
					$result = $batch->commit( $snapshot, $run, $write );
					$run->after_publication( $batch->names, $signer );
				},
				true
			);
			return $result ?? throw AttachmentWrite::busy();
		} catch ( \Throwable $error ) {
			$batch->discard_unpublished();
			throw $error;
		}
	}

	/** @param array<string, mixed> $entry */
	public function collect( array $entry ): void {
		$this->entries[] = $entry;
	}

	/** @param array<int|string, mixed> $validation */
	public function defer_validation( array $validation ): void {
		$this->validation = $validation;
	}

	/** @return array<string, string> */
	public function active( string $path ): array {
		$source = $this->sources[ basename( $path ) ] ?? null;
		return null === $source ? array() : IssuedCredentials::signed_download( $this->id, $source );
	}

	/** @param array<string, ?string> $names */
	public static function retry( CopySigning $run, LabelState $state, array $names ): void {
		$id       = $run->id;
		$snapshot = AttachmentWrite::snapshot( $id );
		$previous = DownloadRendition::paths( $id );
		$paths    = array_filter( $previous );
		if ( ! $paths || $state->to_array() !== $snapshot['label']?->to_array() || isset( $snapshot['check']['withdrawal'] ) || array_filter( $names ) !== array_map( 'basename', $paths ) ) {
			return;
		}
		$file = $snapshot['binding']['served_path'];
		// Only a new render can replace a retired copy or change the credit in its pixels.
		$open = ProtectionMode::Open === ProtectionMode::current();
		foreach ( $paths as $key => $path ) {
			$size = DownloadRendition::FILE === $key ? 'big' : 'small';
			if ( $open ? dirname( $file ) !== dirname( $path ) : ! PrivateCopies::eligible( $id, $path, $size ) ) {
				return;
			}
		}
		$targets   = array_intersect_key( DownloadRendition::staging_paths( PrivateCopies::target( $id, $file ) ), $paths );
		$workspace = ImageWorkspace::directory() ?? throw AttachmentWrite::busy();
		$batch     = new self( $id, array_map( 'basename', $targets ) + DownloadRendition::NONE, $previous, $workspace, dirname( (string) reset( $targets ) ) );
		try {
			foreach ( $targets as $key => $destination ) {
				$target = $workspace . '/' . basename( $destination );
				if ( ! isset( $paths[ $key ] ) || ! copy( $paths[ $key ], $target ) ) {
					throw AttachmentWrite::busy();
				}
				$batch->sources[ basename( $target ) ] = $paths[ $key ];
			}
			$signer = new DownloadSigner( $id, $state, $run, $batch );
			DownloadRendition::sign_each( $signer, $batch->directory, $batch->names );
			if ( null !== $run->reason() ) {
				return;
			}
			$batch->finish_retry( $snapshot, $names, $run, $signer );
		} catch ( CopyChanged ) {
			return;
		} finally {
			$batch->discard_unpublished();
		}
	}

	/**
	 * @param Snapshot $snapshot
	 * @param array<string, ?string> $names
	 */
	private function finish_retry( array $snapshot, array $names, CopySigning $run, DownloadSigner $signer ): void {
		if ( $this->entries ) {
			$this->retain_unchanged();
			$this->verify( $signer->certificate, $run );
			$this->commit( $snapshot, $run, fn ( callable $guard ) => ImageFiles::commit_metadata( $this->id, $this->names, fn ( array $meta ) => $this->install( $meta, $guard ) ) );
			$names = $this->names;
		} else {
			AttachmentWrite::validate( $this->id, $snapshot, $snapshot['check'] );
		}
		$run->after_publication( $names, $signer );
	}

	private function retain_unchanged(): void {
		foreach ( $this->sources as $name => $source ) {
			$active  = IssuedCredentials::signed_download( $this->id, $source );
			$changed = array_column( array_filter( $this->entries, static fn ( array $entry ): bool => $entry['download_name'] === $name ), 'kind' );
			if ( in_array( IssuedCredentials::KIND_MARK, $changed, true ) ) {
				continue;
			}
			foreach ( IssuedCredentials::active( $this->id ) as $entry ) {
				$kind = $entry['kind'] ?? null;
				if ( is_string( $kind ) && isset( $active[ $kind ] ) && basename( $source ) === ( $entry['download_name'] ?? null ) && ! in_array( $kind, $changed, true ) ) {
					$entry['download_name'] = $name;
					array_unshift( $this->entries, $entry );
				}
			}
		}
	}

	public function requires_certificate(): bool {
		if ( $this->sources || in_array( IssuedCredentials::KIND_CERT, array_column( $this->entries, 'kind' ), true ) ) {
			return true;
		}
		$prior = array_filter( array_column( IssuedCredentials::active( $this->id, IssuedCredentials::KIND_CERT ), 'download_name' ), 'is_string' );
		return array() !== array_intersect( $prior, array_map( 'basename', array_filter( $this->previous ) ) );
	}

	private function verify( ?string $certificate, CopySigning $run ): void {
		$certified = array();
		foreach ( $this->entries as $entry ) {
			$name = $entry['download_name'] ?? null;
			$hash = $entry['signed_file_hash'] ?? null;
			if ( ! is_string( $name ) || ! is_string( $hash ) ) {
				throw AttachmentWrite::busy();
			}
			$this->hashes[ $name ] = $hash;
			if ( IssuedCredentials::KIND_CERT === $entry['kind'] ) {
				if ( $certificate !== $entry['id'] ) {
					self::signing_failed( $run );
				}
				$certified[] = $name;
			}
		}
		$names = array_filter( $this->names );
		if ( array_diff( $names, $certified ) && $this->requires_certificate() ) {
			self::signing_failed( $run );
		}
		foreach ( $names as $name ) {
			$path                    = $this->directory . '/' . $name;
			$this->hashes[ $name ] ??= is_file( $path ) ? (string) hash_file( 'sha256', $path ) : '';
		}
	}

	private static function signing_failed( CopySigning $run ): never {
		$failure = new ApiError( ApiError::SERVER, retry_after: $run->retry_after() );
		throw $failure;
	}

	/**
	 * @template T
	 * @param Snapshot $snapshot
	 * @param callable(callable(): void, self): T $write
	 * @return T
	 */
	private function commit( array $snapshot, CopySigning $run, callable $write ): mixed {
		$result = AttachmentWrite::locked(
			$this->id,
			function ( callable $owned ) use ( $snapshot, $run, $write ) {
				$guard = function () use ( $owned, $snapshot, $run ): void {
					$owned();
					AttachmentWrite::validate( $this->id, $snapshot, $snapshot['check'] );
					if ( DownloadRendition::paths( $this->id ) !== $this->previous ) {
						throw new CopyChanged();
					}
					foreach ( $this->hashes as $name => $hash ) {
						$run->assert_unchanged( $this->installed[ $name ] ?? $this->directory . '/' . $name, $hash );
					}
				};
				$guard();
				$this->install_copies( $snapshot['binding']['served_path'] );
				$value = $write( $guard, $this );
				if ( null !== $this->validation && FileBinding::unchanged( $this->id, $snapshot['binding'] ) ) {
					self::after_commit(
						function () use ( $owned ): void {
							$owned();
							C2paEmbedder::persist_validation( $this->id, $this->validation );
						}
					);
				}
				return $value;
			}
		);
		if ( $this->withdraw ) {
			self::after_commit( fn () => IssuedCredentials::withdraw_declarations( $this->id, $this->withdraw ) );
		}
		return $result;
	}

	private function install_copies( string $attached ): void {
		// Check the destination again because download protection or credits may have changed during signing.
		$current = PrivateCopies::target( $this->id, $attached );
		$prefix  = pathinfo( $current, PATHINFO_FILENAME ) . '-hypertyr-';
		foreach ( array_filter( $this->names ) as $name ) {
			$target = $this->destination . '/' . $name;
			if ( dirname( $current ) !== $this->destination || ! str_starts_with( $name, $prefix ) || file_exists( $target ) ) {
				throw new CopyChanged();
			}
			ImageFiles::swap( $this->directory . '/' . $name, $target );
			$this->installed[ $name ] = $target;
		}
	}

	// A busy follow-up cannot undo publication because the metadata already points to the signed downloads.
	private static function after_commit( callable $follow_up ): void {
		try {
			$follow_up();
		} catch ( LabelError $error ) {
			if ( AttachmentWrite::BUSY !== $error->reason ) {
				throw $error;
			}
		}
	}

	/** @return array<string, mixed> */
	public function credentials(): array {
		if ( ! $this->entries ) {
			return array();
		}
		$records = IssuedCredentials::all( $this->id );
		foreach ( $this->entries as $entry ) {
			$this->withdraw = array_merge( $this->withdraw, IssuedCredentials::merge_entry( $records, $entry ) );
		}
		return array( AttachmentState::CREDENTIALS_META => $records );
	}

	/** @param array<int|string, mixed> $meta */
	public function install( array $meta, callable $guard ): void {
		LabelPublication::save( $this->id, array( '_wp_attachment_metadata' => $meta ) + $this->credentials(), $guard );
	}

	private function discard_unpublished(): void {
		AttachmentState::forget_cached_meta( $this->id );
		$current = DownloadRendition::paths( $this->id );
		foreach ( array_filter( $this->names ) as $name ) {
			$path = $this->installed[ $name ] ?? $this->directory . '/' . $name;
			if ( ! in_array( $path, $current, true ) && is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}
}
