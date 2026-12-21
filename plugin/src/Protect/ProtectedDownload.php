<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Check\Certificates;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Media\PublicFacts;
use Hypertyr\Media\RenderVersion;

final class ProtectedDownload {

	private const ID      = 'hypertyr_download';
	private const SIZE    = 'hypertyr_size';
	private const VERSION = 'hypertyr_version';
	private const SIZES   = array(
		'big'   => DownloadRendition::FILE,
		'small' => DownloadRendition::SMALL,
	);

	public static function register(): void {
		add_filter( 'query_vars', self::query_vars( ... ) );
		add_action( 'parse_request', self::serve( ... ), 0 );
	}

	/**
	 * @param array<string> $vars
	 * @return array<string>
	 */
	public static function query_vars( array $vars ): array {
		return array_merge( $vars, array( self::ID, self::SIZE, self::VERSION ) );
	}

	private static function version( int $id, string $size, string $path ): ?string {
		$parts = array( $id, $size, basename( $path ), RenderVersion::get( $id ), ProtectionService::current()['revision'] ?? '' );
		return DownloadKey::reference( 'version', implode( '|', $parts ) );
	}

	public static function url( int $id, string $size, string $path ): ?string {
		if ( ProtectionMode::Credited !== ProtectionMode::current() || ! Authorship::downloadable( $id ) || ! PrivateCopies::eligible( $id, $path, $size ) ) {
			return null;
		}
		$version = self::version( $id, $size, $path );
		if ( null === $version ) {
			return null;
		}
		return add_query_arg(
			array(
				self::ID      => $id,
				self::SIZE    => $size,
				self::VERSION => $version,
			),
			home_url( '/' )
		);
	}

	private static function published( int $id ): bool {
		return 'attachment' === get_post_type( $id ) && PublicFacts::is_public( $id, require_unprotected: true )
			&& null !== AttachmentState::label_state( $id ) && ! isset( AttachmentState::test( $id )['withdrawal'] );
	}

	// A queued withdrawal must take effect before the replacement render runs.
	private static function active_certificate( int $id ): bool {
		$certificate = Certificates::active_id( $id ) ?? Certificates::linked_id( $id );
		if ( null === $certificate || ! Certificates::label_matches( $id ) ) {
			$placement = AttachmentState::label_state( $id )?->placement;
			return null !== $placement && ! isset( $placement['verified_pill'] ) && empty( $placement['detect'] );
		}
		try {
			$facts = Certificates::create()->facts( $certificate, fresh: true );
		} catch ( ApiError ) {
			return false;
		}
		if ( null !== WithdrawnPills::withdrawal( $facts ) ) {
			WithdrawnPills::queue( $id );
		}
		return 'active' === ( $facts['status'] ?? null );
	}

	/** @return array{path: string, name: string, mime: string, stream: \SplFileObject}|null */
	public static function authorize( int $id, string $size, string $version ): ?array {
		if ( $id < 1 || ! isset( self::SIZES[ $size ] ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $version ) || ProtectionMode::Credited !== ProtectionMode::current() || ! self::published( $id ) ) {
			return null;
		}
		$key  = self::SIZES[ $size ];
		$path = DownloadRendition::paths( $id )[ $key ];
		if ( null === $path || ! PrivateCopies::eligible( $id, $path, $size ) || ! hash_equals( self::version( $id, $size, $path ) ?? '', $version ) ) {
			return null;
		}
		$mime = wp_get_image_mime( $path );
		$hash = hash_file( 'sha256', $path );
		if ( ! in_array( $mime, AttachmentState::MIMES, true ) || false === $hash || ! self::active_certificate( $id ) ) {
			return null;
		}
		$credited = null !== Authorship::credit( $id );
		// The browser sees the link version. Only WordPress can derive the service reference.
		$ref = DownloadKey::reference( 'approval', $hash . '|' . $version );
		if ( null === $ref || ! ProtectionService::allows_download( $ref, $size, $credited ) ) {
			return null;
		}
		return self::open_current( $id, $size, $version, $path, $mime, $hash );
	}

	// A replacement or withdrawal while the grant was in flight invalidates it.
	/** @return array{path: string, name: string, mime: string, stream: \SplFileObject}|null */
	private static function open_current( int $id, string $size, string $version, string $path, string $mime, string $hash ): ?array {
		AttachmentState::forget_cached_meta( $id );
		$state = AttachmentState::label_state( $id );
		if ( null === $state || ! self::published( $id ) || DownloadRendition::paths( $id )[ self::SIZES[ $size ] ] !== $path || ! PrivateCopies::eligible( $id, $path, $size ) || ! hash_equals( self::version( $id, $size, $path ) ?? '', $version ) ) {
			return null;
		}
		// Stream the same handle that was checked even if the filename is replaced.
		try {
			$stream = new \SplFileObject( $path, 'rb' );
			$digest = hash_init( 'sha256' );
			while ( ! $stream->eof() ) {
				$bytes = $stream->fread( 65536 );
				if ( false === $bytes ) {
					return null;
				}
				hash_update( $digest, $bytes );
			}
			if ( ! hash_equals( $hash, hash_final( $digest ) ) ) {
				return null;
			}
			$stream->rewind();
		} catch ( \RuntimeException ) {
			return null;
		}
		return array(
			'path'   => $path,
			'mime'   => $mime,
			'stream' => $stream,
			'name'   => sanitize_file_name( DownloadRendition::download_names( $state )[ $size ] ),
		);
	}

	public static function serve( \WP $wp ): void {
		$vars = $wp->query_vars;
		if ( ! isset( $vars[ self::ID ] ) ) {
			return;
		}
		nocache_headers();
		$size    = $vars[ self::SIZE ] ?? null;
		$version = $vars[ self::VERSION ] ?? null;
		$id      = $vars[ self::ID ];
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$file    = 'GET' === $method && is_string( $id ) && ctype_digit( $id ) && is_string( $size ) && is_string( $version )
			? self::authorize( (int) $id, $size, $version )
			: null;
		if ( null === $file || headers_sent() ) {
			status_header( 404 );
			exit;
		}
		status_header( 200 );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . $file['mime'] );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $file['name'] ) . '"' );
		header( 'Content-Length: ' . $file['stream']->getSize() );
		$file['stream']->fpassthru();
		exit;
	}
}
