<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Credit;
use Hypertyr\Authorship\Rights;
use Hypertyr\Check\Certificates;
use Hypertyr\Connection\Connection;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\BadgeChooser;
use Hypertyr\Label\Compositor;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelState;
use Hypertyr\Label\Metadata;
use Hypertyr\Label\Placement;
use Hypertyr\Label\QrMatrix;
use Hypertyr\Label\QrPill;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Protect\PrivateCopies;
use Hypertyr\Protect\ProtectedDownload;
use Hypertyr\Support\Settings;

final class DownloadRendition {

	public const FILE  = 'hypertyr_download';
	public const SMALL = 'hypertyr_download_small';

	private const INFIXES = array(
		self::FILE  => '-hypertyr-big-',
		self::SMALL => '-hypertyr-small-',
	);

	public const NONE = array(
		self::FILE  => null,
		self::SMALL => null,
	);

	private const SMALL_SCALE = 0.5;
	// Because Small never drops a QR code Big carries and must stay a real choice.
	private const NEAR_BIG    = 0.8;
	private const NAME_PREFIX = 'hypertyr_';
	private const BIG_NAME    = 'big';
	private const SMALL_NAME  = 'small';

	public static function path( int $id ): ?string {
		return self::paths( $id )[ self::FILE ];
	}

	public static function url( int $id ): ?string {
		return self::url_of( $id, self::FILE );
	}

	public static function small_url( int $id ): ?string {
		return self::url_of( $id, self::SMALL );
	}

	/**
	 * @param array<int|string, mixed> $meta
	 * @return array{hypertyr_download: ?string, hypertyr_download_small: ?string}
	 */
	public static function names( array $meta ): array {
		$file  = $meta[ self::FILE ] ?? null;
		$small = $meta[ self::SMALL ] ?? null;
		return array(
			self::FILE  => is_string( $file ) && '' !== $file ? basename( $file ) : null,
			self::SMALL => is_string( $small ) && '' !== $small ? basename( $small ) : null,
		);
	}

	/**
	 * @return array{hypertyr_download: ?string, hypertyr_download_small: ?string}
	 */
	public static function paths( int $id ): array {
		$paths    = self::NONE;
		$raw_meta = wp_get_attachment_metadata( $id, true );
		$names    = self::names( is_array( $raw_meta ) ? $raw_meta : array() );
		if ( array() === array_filter( $names ) ) {
			return $paths;
		}
		$attached = (string) get_attached_file( $id, true );
		if ( '' === $attached ) {
			return $paths;
		}
		$dir = dirname( $attached );
		foreach ( array_filter( $names ) as $key => $name ) {
			$paths[ $key ] = PrivateCopies::available( $id, $name, $dir );
		}
		return $paths;
	}

	/**
	 * @return array{big: string, small: string}
	 */
	public static function download_names( LabelState $state ): array {
		$name = '' !== $state->backup->source_name
			? $state->backup->source_name
			: (string) preg_replace( '/^\d+-[A-Za-z0-9]{8}-/', '', $state->backup->original );
		$info = pathinfo( $name );
		$ext  = isset( $info['extension'] ) ? '.' . $info['extension'] : '';
		return array(
			self::BIG_NAME   => self::NAME_PREFIX . $name,
			self::SMALL_NAME => self::NAME_PREFIX . $info['filename'] . '_small' . $ext,
		);
	}

	public static function remove( int $id ): void {
		AttachmentWrite::locked(
			$id,
			static function ( callable $assert_owned ) use ( $id ): void {
				$assert_owned();
				self::remove_while_locked( $id );
			}
		);
	}

	public static function remove_while_locked( int $id ): void {
		if ( array() !== array_filter( self::paths( $id ) ) ) {
			$raw_meta = wp_get_attachment_metadata( $id, true );
			$meta     = array_merge( is_array( $raw_meta ) ? $raw_meta : array(), self::NONE );
			AttachmentWrite::install_render( $id, $meta, null );
			AttachmentState::forget_cached_meta( $id );
		}
		self::delete_copies( $id );
		IssuedCredentials::withdraw_declarations( $id );
	}

	private static function attachment_for_cleanup( int $id ): string {
		$attached = (string) get_attached_file( $id, true );
		if ( '' === $attached ) {
			$raw_rel  = get_post_meta( $id, '_wp_attached_file', true );
			$relative = is_string( $raw_rel ) ? $raw_rel : '';
			$upload   = wp_upload_dir();
			$basedir  = is_string( $upload['basedir'] ?? null ) ? $upload['basedir'] : '';
			$attached = '' !== $relative && '' !== $basedir ? trailingslashit( $basedir ) . ltrim( $relative, '/' ) : '';
		}
		return $attached;
	}

	public static function delete_copies( int $id ): void {
		PrivateCopies::cleanup( $id );
		$attached = self::attachment_for_cleanup( $id );
		if ( '' === $attached ) {
			return;
		}
		$dir = dirname( $attached );
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$stem     = pathinfo( $attached, PATHINFO_FILENAME );
		$prefixes = array_map( static fn ( string $infix ): string => $stem . $infix, self::INFIXES );
		$entries  = scandir( $dir );
		foreach ( is_array( $entries ) ? $entries : array() as $name ) {
			foreach ( $prefixes as $prefix ) {
				if ( str_starts_with( $name, $prefix ) ) {
					wp_delete_file_from_directory( $dir . '/' . $name, $dir );
				}
			}
		}
	}

	public static function refresh( int $id, ?Compositor $compositor = null ): void {
		$snapshot = AttachmentWrite::snapshot( $id );
		$state    = $snapshot['label'];
		$plan     = self::prepare( $state, $snapshot['certificate'], isset( $snapshot['check']['withdrawal'] ) );
		$locked   = PaidDownloads::publish(
			$id,
			$snapshot,
			$state,
			$plan,
			$compositor,
			static function ( callable $assert_owned, ?PaidDownloads $paid ) use ( $id, $snapshot, $state, $plan, $compositor ): array {
				AttachmentWrite::validate( $id, $snapshot, $snapshot['check'] );
				$previous = array_filter( self::paths( $id ) );
				$file     = ImageFiles::attached( $id );
				$names    = $paid->names ?? ( null === $state ? self::NONE : self::stage( $id, $state, $plan, $assert_owned, Authorship::burned_credit( $id ), $compositor ) );
				$staged   = array_filter( $names );
				if ( array() === $staged && array() === $previous ) {
					self::delete_copies( $id );
					return self::NONE;
				}
				$guard = static function () use ( $id, $snapshot, $assert_owned ): void {
					AttachmentWrite::validate( $id, $snapshot, $snapshot['check'] );
					$assert_owned();
				};
				self::install_refresh( $id, $snapshot['check'], $names, $paid, $guard, PrivateCopies::directory( $id, $names, dirname( $file ) ) );
				if ( array() === $staged ) {
					self::delete_copies( $id );
					return self::NONE;
				}
				foreach ( $previous as $path ) {
					wp_delete_file( $path );
				}
				return null === $paid ? $names : self::NONE;
			}
		);
		$names    = self::names( $locked );
		if ( null !== $state && array() !== array_filter( $names ) ) {
			self::sign_copies( $id, $state, $names );
		}
	}

	/**
	 * @param array<int|string, mixed> $check
	 * @param array<string, ?string> $names
	 */
	private static function install_refresh( int $id, array $check, array $names, ?PaidDownloads $paid, callable $guard, string $dir ): void {
		try {
			$guard();
			$raw_meta = wp_get_attachment_metadata( $id, true );
			$meta     = array_merge( is_array( $raw_meta ) ? $raw_meta : array(), $names );
			if ( null === $paid ) {
				AttachmentWrite::install_render( $id, $meta, $check );
			} else {
				$paid->install( $meta, $guard );
			}
		} catch ( \Throwable $error ) {
			if ( null === $paid ) {
				self::delete_staged( $dir, $names );
			}
			throw $error;
		}
		AttachmentState::forget_cached_meta( $id );
	}

	public static function prepare( ?LabelState $state, ?string $certificate, bool $withdrawn = false ): DownloadPlan {
		if ( null === $state || $withdrawn ) {
			return DownloadPlan::withheld();
		}
		return self::for_placement( Placement::from_array( $state->placement ), $certificate );
	}

	public static function for_placement( Placement $placement, ?string $certificate ): DownloadPlan {
		if ( null === $certificate || ! $placement->is_checked() ) {
			return DownloadPlan::offered();
		}
		try {
			$certificates = Certificates::create();
			if ( null !== WithdrawnPills::withdrawal( $certificates->facts( $certificate ) ) ) {
				return DownloadPlan::withheld();
			}
			return DownloadPlan::offered( self::allowed() ? $certificates->qr( $certificate ) : null );
		} catch ( ApiError ) {
			return DownloadPlan::offered();
		}
	}

	/**
	 * @return array{hypertyr_download: ?string, hypertyr_download_small: ?string}
	 */
	public static function stage( int $id, LabelState $state, ?DownloadPlan $plan, callable $assert_owned, ?Credit $credit = null, ?Compositor $compositor = null, ?string $workspace = null ): array {
		if ( null === $plan || ! $plan->copies ) {
			return self::NONE;
		}
		$attached     = ImageFiles::attached( $id );
		$original     = ImageFiles::unscaled_original( $id );
		$placement    = Placement::from_array( $state->placement );
		$compositor ??= Compositor::create();
		$compositor->preflight( $placement, null !== $plan->qr );
		$rights  = Rights::ensure( $id );
		$record  = Metadata::record(
			$state->kind,
			Authorship::credit( $id ),
			$rights['ai_training_optout'],
			$rights['copyright'],
			$placement->is_checked(),
			ResultName::checked_title( $placement )
		);
		$targets = self::staging_paths( PrivateCopies::target( $id, $attached ) );
		if ( null !== $workspace ) {
			$targets = array_map( static fn ( string $target ): string => $workspace . '/' . basename( $target ), $targets );
		}
		$finish  = static function ( string $stage ) use ( $original, $record, $assert_owned ): void {
			if ( ! Metadata::write( $original, $stage, $record ) ) {
				throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
			}
			$assert_owned();
		};
		$sources = self::sources( $original, $placement, $plan->qr, $credit, $compositor );
		$staged  = array();
		try {
			foreach ( array_filter( $sources ) as $key => $source ) {
				self::burn( $source, $targets[ $key ], $placement, $plan->qr, $finish, $credit, $compositor );
				$staged[ $key ] = basename( $targets[ $key ] );
			}
		} catch ( \Throwable $error ) {
			self::delete_staged( dirname( $targets[ self::FILE ] ), $staged );
			throw $error;
		} finally {
			foreach ( $sources as $source ) {
				if ( null !== $source && $source !== $original ) {
					wp_delete_file( $source );
				}
			}
		}
		return array(
			self::FILE  => $staged[ self::FILE ] ?? null,
			self::SMALL => $staged[ self::SMALL ] ?? null,
		);
	}

	/** @return array<string, string> */
	public static function staging_paths( string $attached ): array {
		$info = pathinfo( $attached );
		$base = dirname( $attached ) . '/' . $info['filename'];
		$ext  = isset( $info['extension'] ) && '' !== $info['extension'] ? '.' . $info['extension'] : '';
		return array_map(
			static fn ( string $infix ): string => $base . $infix . wp_generate_uuid4() . $ext,
			self::INFIXES
		);
	}

	// Runs external watermark / signed C2PA uploads outside AttachmentWrite::locked() so the 60s lease never expires.
	/**
	 * @param array<string, ?string> $names
	 */
	public static function sign_copies( int $id, LabelState $state, array $names ): void {
		$attached = (string) get_attached_file( $id, true );
		if ( '' === $attached ) {
			return;
		}
		CopySigning::run(
			$id,
			$names,
			static function ( CopySigning $run ) use ( $id, $state, $attached, $names ): void {
				$signer = new DownloadSigner( $id, $state, $run );
				if ( null === $signer->certificate ) {
					self::sign_each( $signer, PrivateCopies::directory( $id, $names, dirname( $attached ) ), $names );
					$signer->sign_sizes();
				} else {
					PaidDownloads::retry( $run, $state, $names );
				}
			}
		);
	}

	/**
	 * @param array<string, ?string> $names
	 */
	public static function sign_each( DownloadSigner $signer, string $dir, array $names ): void {
		foreach ( array_filter( $names ) as $key => $name ) {
			$target = $dir . '/' . basename( $name );
			if ( is_file( $target ) ) {
				$signer->sign( $target, self::SMALL === $key ? self::SMALL_NAME : self::BIG_NAME );
			}
		}
	}

	/**
	 * @param self::FILE|self::SMALL $key
	 */
	private static function url_of( int $id, string $key ): ?string {
		$path = self::paths( $id )[ $key ];
		$base = wp_get_attachment_url( $id );
		if ( null === $path || ! $base ) {
			return null;
		}
		if ( ProtectionMode::Open !== ProtectionMode::current() ) {
			return ProtectedDownload::url( $id, self::FILE === $key ? self::BIG_NAME : self::SMALL_NAME, $path );
		}
		if ( dirname( $path ) !== dirname( (string) get_attached_file( $id, true ) ) ) {
			return null;
		}
		$url = trailingslashit( dirname( $base ) ) . rawurlencode( basename( $path ) );
		return RenderVersion::url( $url, RenderVersion::get( $id ) );
	}

	// Because both copies start from the Original, a rotated one is saved upright.
	/**
	 * @return array{hypertyr_download: string, hypertyr_download_small: ?string}
	 */
	private static function sources( string $original, Placement $placement, ?QrMatrix $qr, ?Credit $credit, Compositor $compositor ): array {
		[ $editor, $rotated ] = ImageFiles::oriented_editor( $original );
		$size                 = $editor->get_size();
		$sources              = array(
			self::FILE  => $original,
			self::SMALL => null,
		);
		if ( $rotated ) {
			$sources[ self::FILE ] = ImageFiles::save_editor( $editor, ImageFiles::temp_for( $original ) )['path'];
		}
		try {
			$scale = self::small_scale( $placement, $qr, $credit, $size['width'], $size['height'], $compositor );
			if ( null !== $scale ) {
				$sources[ self::SMALL ] = self::small_source( $editor, $original, $placement, $size, $scale, $compositor );
			}
		} catch ( \Throwable $error ) {
			if ( $rotated ) {
				wp_delete_file( $sources[ self::FILE ] );
			}
			throw $error;
		}
		return $sources;
	}

	/**
	 * @param array{width: int, height: int} $size
	 */
	private static function small_source( \WP_Image_Editor $editor, string $original, Placement $placement, array $size, float $scale, Compositor $compositor ): ?string {
		$small_width  = (int) round( $size['width'] * $scale );
		$small_height = (int) round( $size['height'] * $scale );
		if ( $small_width >= $size['width'] || $small_height >= $size['height'] ) {
			return null;
		}
		if ( ! self::small_keeps_its_pill( $placement, $size, $scale, $small_width, $small_height, $compositor ) || true !== $editor->resize( $small_width, $small_height, true ) ) {
			return null;
		}
		return ImageFiles::save_editor( $editor, ImageFiles::temp_for( $original ) )['path'];
	}

	// Because a QR code needs room, Small grows to its floor or drops past NEAR_BIG.
	private static function small_scale( Placement $placement, ?QrMatrix $qr, ?Credit $credit, int $width, int $height, Compositor $compositor ): ?float {
		if ( null === $qr ) {
			return self::SMALL_SCALE;
		}
		$floor = $compositor->qr_floor_scale( $width, $height, new QrPill( $placement, $qr ), $credit );
		if ( ! is_finite( $floor ) ) {
			return self::SMALL_SCALE;
		}
		return $floor > self::NEAR_BIG ? null : max( self::SMALL_SCALE, $floor );
	}

	/**
	 * @param array{width: int, height: int} $size
	 */
	private static function small_keeps_its_pill( Placement $placement, array $size, float $scale, int $small_width, int $small_height, Compositor $compositor ): bool {
		$choice = ( new BadgeChooser() )->choose(
			array(
				'imageWidth'   => $size['width'],
				'imageHeight'  => $size['height'],
				'size'         => $placement->size,
				'aspect'       => $compositor->aspect( $placement ),
				'scale'        => $scale,
				'windowWidth'  => $small_width,
				'windowHeight' => $small_height,
				'target'       => 'rendition',
			)
		);
		return 'pill' === $choice['form'];
	}

	private static function burn( string $source, string $target, Placement $placement, ?QrMatrix $qr, callable $finish, ?Credit $credit, Compositor $compositor ): void {
		$temp = ImageFiles::temp_for( $target );
		try {
			if ( null === $qr || ! self::burned_with_qr( $compositor, $source, $temp, new QrPill( $placement, $qr ), $credit ) ) {
				$compositor->burn( $source, $temp, $placement, $credit );
			}
			$finish( $temp );
			ImageFiles::swap( $temp, $target );
		} finally {
			if ( is_file( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}

	// Because a copy too small for a QR code that scans keeps its plain pill.
	private static function burned_with_qr( Compositor $compositor, string $source, string $temp, QrPill $pill, ?Credit $credit ): bool {
		try {
			$compositor->burn_with_qr( $source, $temp, $pill, $credit );
		} catch ( LabelError $error ) {
			if ( 'no_qr' !== $error->reason ) {
				throw $error;
			}
			return false;
		}
		return true;
	}

	/**
	 * @param array<string, ?string> $names
	 */
	private static function delete_staged( string $dir, array $names ): void {
		foreach ( array_filter( $names ) as $name ) {
			wp_delete_file( $dir . '/' . $name );
		}
	}

	public static function allowed(): bool {
		return Connection::effective_account()->can( 'qr' ) && (bool) Settings::get( 'qr' );
	}
}
