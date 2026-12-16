<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ReleaseLayout {

	/** @var array<string, bool> */
	private array $directories = array(
		ReleaseVerifier::RELEASE_META_FILE => false,
		ReleaseVerifier::MANIFEST_FILE     => false,
		ReleaseVerifier::SIGNATURE_FILE    => false,
		'assets'                           => true,
	);

	public function __construct( VerifiedManifest $manifest, bool $paired ) {
		if ( $paired ) {
			$this->directories[ ReleaseVerifier::LOCKUPS_FILE ] = false;
		}
		foreach ( $manifest->assets() as $asset ) {
			$file                       = 'assets/' . $asset->id;
			$this->directories[ $file ] = false;
			for ( $dir = dirname( $file ); 'assets' !== $dir; $dir = dirname( $dir ) ) {
				$this->directories[ $dir ] = true;
			}
		}
	}

	public static function for_cleanup( string $release, string $release_id ): self {
		$bytes     = PrivateFileOps::read_bounded_regular_file( $release . DIRECTORY_SEPARATOR . ReleaseVerifier::MANIFEST_FILE, PackLimits::MAX_MANIFEST_BYTES );
		$signature = PrivateFileOps::read_bounded_regular_file( $release . DIRECTORY_SEPARATOR . ReleaseVerifier::SIGNATURE_FILE, PackLimits::SIGNATURE_BYTES );
		$manifest  = ( new ManifestParser() )->parse_verified( $bytes, $signature );
		$primary   = ReleasePointer::from_manifest( $manifest, 0 )->release_id;
		$paired    = 1 === preg_match( ReleasePointer::PAIRED_ID_PATTERN, $release_id );
		if ( $paired ? ! str_starts_with( $release_id, $primary . '-' ) : ! hash_equals( $primary, $release_id ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Stored manifest does not identify this release.' );
		}
		return new self( $manifest, $paired );
	}

	public function assert_no_foreign_entries( string $release ): void {
		$this->inspect_directory( $release, '' );
	}

	private function inspect_directory( string $directory, string $prefix ): void {
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $directory ) );
		if ( false === $entries ) {
			throw new BrandVerificationException( 'invalid_destination', 'Cannot inspect the release safely.' );
		}
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			$relative = $prefix . $entry;
			$path     = $directory . DIRECTORY_SEPARATOR . $entry;
			$stat     = StagingWriter::run_quiet( static fn (): array|false => lstat( $path ) );
			$type     = ( $stat['mode'] ?? 0 ) & 0170000;
			$is_dir   = $this->directories[ $relative ] ?? null;
			if ( true === $is_dir && 0040000 === $type ) {
				$this->inspect_directory( $path, $relative . '/' );
			} elseif ( false !== $is_dir || 0100000 !== $type || 1 !== ( $stat['nlink'] ?? null ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Release contains a link or unrelated entry.' );
			}
		}
	}
}
