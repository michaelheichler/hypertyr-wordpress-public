<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Api\ApiError;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionState;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\ImageFiles;
use Hypertyr\Media\PaidDownloads;
use Hypertyr\Support\Crypto;
use Hypertyr\Support\LocalFiles;
use Hypertyr\Support\Settings;

/**
 * @phpstan-type Prepared array{asset_sha256: string, mime_type: string, insert_offset: int, extra_exclusions: list<array{start: int, length: int}>}
 * @phpstan-type SigningContext array{attachment_id: int, target_path: string, target_raw: string, target_hash: string, original_path: string, att_hash: string, prepared: Prepared, payload: array<string, mixed>, extracted: ?array<string, mixed>}
 */
final class C2paEmbedder {

	public const SUPPORTED_MIMES = array( 'image/jpeg', 'image/png', 'image/webp' );

	public static function detect_mime( string $path ): ?string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$mime = wp_get_image_mime( $path );
		return in_array( $mime, self::SUPPORTED_MIMES, true ) ? $mime : null;
	}

	public static function strip_existing_c2pa( string $path, ?string $mime = null ): bool {
		$raw = is_file( $path ) && is_readable( $path ) ? LocalFiles::read( $path ) : false;
		if ( ! is_string( $raw ) || strlen( $raw ) < 12 ) {
			return false;
		}
		$mime = $mime ?? C2paContainer::mime_of( $raw );
		if ( null === $mime || ! in_array( $mime, self::SUPPORTED_MIMES, true ) ) {
			return false;
		}
		$cleaned = C2paContainer::strip_bytes( $raw, $mime );
		if ( null === $cleaned ) {
			return false;
		}
		return $cleaned === $raw || self::atomic_write( $path, $cleaned, hash( 'sha256', $raw ) );
	}

	/**
	 * @return Prepared|null
	 */
	public static function prepare( string $path, ?string $mime = null ): ?array {
		$raw = is_file( $path ) && is_readable( $path ) ? LocalFiles::read( $path ) : false;
		return is_string( $raw ) && strlen( $raw ) >= 12 ? self::prepare_bytes( $raw, $mime ) : null;
	}

	public static function splice( string $path, string $mime, string $embeddable_bytes, int $insert_offset ): bool {
		if ( '' === $embeddable_bytes || $insert_offset < 2 || ! is_file( $path ) ) {
			return false;
		}
		$raw = LocalFiles::read( $path );
		if ( ! is_string( $raw ) || strlen( $raw ) < 12 ) {
			return false;
		}
		$out = self::build_spliced_bytes( $raw, $embeddable_bytes, array( $mime, $insert_offset ) );
		return null !== $out && self::atomic_write( $path, $out, hash( 'sha256', $raw ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function sign_and_embed( int $attachment_id, string $target_path, LabelKind $kind, bool $training_mining_prohibited, bool $retry_transient = false ): ?array {
		if ( ! self::declarations_enabled() ) {
			return null;
		}
		$source_ai_declared = AttachmentState::provenance( $attachment_id )->has_ai_signal();
		if ( LabelKind::HumanGenerated === $kind && $source_ai_declared ) {
			return null;
		}
		$context = self::prepare_signing_context( $attachment_id, $target_path, $training_mining_prohibited );
		if ( null === $context ) {
			return null;
		}
		$role = self::declarant_role();
		$body = array_merge(
			$context['payload'],
			array(
				'declared_label'     => $kind->value,
				'declarant_role'     => $role,
				'source_ai_declared' => $source_ai_declared,
			)
		);
		try {
			$response = self::request_declaration( $body, null !== $context['extracted'] );
		} catch ( ApiError $error ) {
			if ( $retry_transient && ! Connection::is_usable() ) {
				$failure = new ApiError( 'declaration_unsigned', esc_html__( 'The C2PA signature is missing.', 'hypertyr' ), $error->status, $error->retry_after );
				throw $failure;
			}
			if ( $retry_transient && $error->is_transient() ) {
				throw $error;
			}
			return null;
		}
		$signed_hash = self::apply_signed_response( $context, $response );
		return null === $signed_hash ? null : array(
			'declaration_id'   => sanitize_text_field( self::string_field( $response, 'declaration_id' ) ),
			'signed_at'        => sanitize_text_field( self::string_field( $response, 'signed_at' ) ),
			'declarant_role'   => $role,
			'asset_sha256'     => $context['prepared']['asset_sha256'],
			'source_hash'      => $context['att_hash'],
			'signed_file_hash' => $signed_hash,
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function sign_and_embed_certificate( int $attachment_id, string $certificate_id, string $target_path, bool $training_mining_prohibited, bool $retry_transient = false, ?PaidDownloads $staged = null ): ?array {
		if ( ! Connection::is_usable() || '' === trim( $certificate_id ) ) {
			return null;
		}
		$context = self::prepare_signing_context( $attachment_id, $target_path, $training_mining_prohibited );
		if ( null === $context ) {
			return null;
		}
		try {
			$response = Connection::client()->sign_certificate_copy( $certificate_id, $context['payload'] );
		} catch ( ApiError $error ) {
			if ( null !== $staged || ( $retry_transient && $error->is_transient() ) ) {
				throw $error;
			}
			return null;
		}
		$signed_hash = self::apply_signed_response( $context, $response, $staged );
		if ( null === $signed_hash ) {
			return null;
		}
		$returned_id = self::string_field( $response, 'certificate_id' );
		return array(
			'certificate_id'   => sanitize_text_field( '' !== $returned_id ? $returned_id : $certificate_id ),
			'signed_at'        => sanitize_text_field( self::string_field( $response, 'signed_at' ) ),
			'asset_sha256'     => $context['prepared']['asset_sha256'],
			'source_hash'      => $context['att_hash'],
			'signed_file_hash' => $signed_hash,
		);
	}

	/**
	 * @return Prepared|null
	 */
	private static function prepare_bytes( string $raw, ?string $mime = null ): ?array {
		$mime = $mime ?? C2paContainer::mime_of( $raw );
		if ( null === $mime || ! in_array( $mime, self::SUPPORTED_MIMES, true ) ) {
			return null;
		}
		if ( 'image/jpeg' === $mime ) {
			return "\xFF\xD8" === substr( $raw, 0, 2 ) ? array(
				'asset_sha256'     => hash( 'sha256', $raw ),
				'mime_type'        => 'image/jpeg',
				'insert_offset'    => 2,
				'extra_exclusions' => array(),
			) : null;
		}
		if ( 'image/png' === $mime ) {
			return self::prepare_png( $raw );
		}
		if ( 'RIFF' !== substr( $raw, 0, 4 ) || 'WEBP' !== substr( $raw, 8, 4 ) ) {
			return null;
		}
		$padded = ( 0 !== strlen( $raw ) % 2 ) ? $raw . "\x00" : $raw;
		return array(
			'asset_sha256'     => C2paContainer::asset_hash_of( $raw, 'image/webp' ),
			'mime_type'        => 'image/webp',
			'insert_offset'    => strlen( $padded ),
			'extra_exclusions' => array(
				array(
					'start'  => 4,
					'length' => 4,
				),
			),
		);
	}

	/**
	 * @return Prepared|null
	 */
	private static function prepare_png( string $raw ): ?array {
		if ( "\x89PNG\r\n\x1A\n" !== substr( $raw, 0, 8 ) || strlen( $raw ) < 33 || 'IHDR' !== substr( $raw, 12, 4 ) ) {
			return null;
		}
		$ihdr_len = C2paContainer::unpack_int( 'N', substr( $raw, 8, 4 ) );
		if ( null === $ihdr_len || 20 + $ihdr_len < 33 || 20 + $ihdr_len > strlen( $raw ) ) {
			return null;
		}
		return array(
			'asset_sha256'     => hash( 'sha256', $raw ),
			'mime_type'        => 'image/png',
			'insert_offset'    => 20 + $ihdr_len,
			'extra_exclusions' => array(),
		);
	}

	/**
	 * @return SigningContext|null
	 */
	private static function prepare_signing_context( int $attachment_id, string $target_path, bool $training_mining_prohibited ): ?array {
		$raw = is_file( $target_path ) && is_readable( $target_path ) ? LocalFiles::read( $target_path ) : false;
		if ( ! is_string( $raw ) || strlen( $raw ) < 12 ) {
			return null;
		}
		$target_info = C2paContainer::inspect_bytes( $raw );
		if ( C2paContainer::STATUS_ABSENT !== $target_info['status'] || null === $target_info['mime'] ) {
			return null;
		}
		$prepared = self::prepare_bytes( $raw, $target_info['mime'] );
		$original = null !== $prepared ? ImageFiles::unscaled_original( $attachment_id ) : '';
		if ( null === $prepared || C2paStore::same_file( $target_path, $original ) ) {
			return null;
		}
		$orig_check = '' !== $original && is_file( $original ) ? C2paStore::inspect_original( $original ) : array(
			'status'    => C2paContainer::STATUS_ABSENT,
			'extracted' => null,
		);
		if ( in_array( $orig_check['status'], array( C2paContainer::STATUS_OVERSIZED, C2paContainer::STATUS_MALFORMED ), true ) ) {
			return null;
		}
		$att_hash = '' !== $original && is_file( $original ) ? (string) hash_file( 'sha256', $original ) : '';
		return array(
			'attachment_id' => $attachment_id,
			'target_path'   => $target_path,
			'target_raw'    => $raw,
			'target_hash'   => hash( 'sha256', $raw ),
			'original_path' => $original,
			'att_hash'      => $att_hash,
			'prepared'      => $prepared,
			'payload'       => self::build_payload( $prepared, $original, array( $att_hash, $training_mining_prohibited, $orig_check['extracted'] ) ),
			'extracted'     => $orig_check['extracted'],
		);
	}

	/**
	 * @param Prepared                                            $prepared
	 * @param array{0: string, 1: bool, 2: ?array<string, mixed>} $source
	 * @return array<string, mixed>
	 */
	private static function build_payload( array $prepared, string $original, array $source ): array {
		[ $att_hash, $training_mining_prohibited, $extracted ] = $source;
		$orig_mime = '' !== $original && is_file( $original ) ? self::detect_mime( $original ) : null;
		$payload   = array(
			'asset_sha256'               => $prepared['asset_sha256'],
			'mime_type'                  => $prepared['mime_type'],
			'insert_offset'              => $prepared['insert_offset'],
			'extra_exclusions'           => $prepared['extra_exclusions'],
			'training_mining_prohibited' => $training_mining_prohibited,
		);
		if ( 64 === strlen( $att_hash ) ) {
			$payload['attachment_hash'] = $att_hash;
		}
		if ( '' !== $original ) {
			$payload['source_filename'] = basename( $original );
		}
		if ( null !== $orig_mime ) {
			$payload['source_mime_type'] = $orig_mime;
		}
		if ( is_array( $extracted ) && is_string( $extracted['sanitized_store'] ?? null ) && '' !== $extracted['sanitized_store'] ) {
			$payload['sanitized_manifest_store_b64'] = Crypto::base64( $extracted['sanitized_store'] );
			$payload['orig_active_manifest_sha256']  = $extracted['active_manifest_payload_sha256'];
			$payload['orig_store_prefix_length']     = $extracted['orig_prefix_length'];
		}
		return $payload;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private static function request_declaration( array $payload, bool $has_chain ): array {
		try {
			return Connection::client()->sign_declaration( $payload );
		} catch ( ApiError $error ) {
			if ( 422 !== $error->status || $has_chain ) {
				throw $error;
			}
		}
		unset( $payload['source_filename'], $payload['source_mime_type'], $payload['sanitized_manifest_store_b64'], $payload['orig_active_manifest_sha256'], $payload['orig_store_prefix_length'] );
		return Connection::client()->sign_declaration( $payload );
	}

	/**
	 * @param SigningContext       $context
	 * @param array<string, mixed> $response
	 */
	private static function apply_signed_response( array $context, array $response, ?PaidDownloads $staged = null ): ?string {
		$prepared = $context['prepared'];
		if ( isset( $response['insert_offset'] ) && is_numeric( $response['insert_offset'] ) && (int) $response['insert_offset'] !== $prepared['insert_offset'] ) {
			return null;
		}
		$assembled = self::assemble_embeddable( $prepared['mime_type'], $context['extracted'], $response );
		if ( null === $assembled ) {
			return null;
		}
		[ $embeddable, $hyp_box ] = $assembled;
		$expected                 = is_numeric( $response['embeddable_length'] ?? null ) ? (int) $response['embeddable_length'] : 0;
		if ( ( $expected > 0 && strlen( $embeddable ) !== $expected ) || ! C2paContainer::validate_embeddable( $prepared['mime_type'], $embeddable ) ) {
			return null;
		}
		$out = self::build_spliced_bytes( $context['target_raw'], $embeddable, array( $prepared['mime_type'], $prepared['insert_offset'] ) );
		if ( null === $out ) {
			return null;
		}
		$out_hash = hash( 'sha256', $out );
		if ( ! self::stage_verify_and_swap( $context, $out, array( $out_hash, $hyp_box ) ) ) {
			return null;
		}
		$validation = $response['source_validation'] ?? null;
		if ( null === $staged ) {
			self::persist_validation( $context['attachment_id'], $validation );
		} elseif ( is_array( $validation ) ) {
			$staged->defer_validation( $validation );
		}
		return $out_hash;
	}

	/**
	 * @param array<string, mixed>|null $extracted
	 * @param array<string, mixed>      $response
	 * @return array{0: string, 1: ?string}|null
	 */
	private static function assemble_embeddable( string $mime, ?array $extracted, array $response ): ?array {
		if ( null !== $extracted ) {
			$hyp_b64   = self::string_field( $response, 'hypertyr_manifest_b64' );
			$hyp_box   = '' !== $hyp_b64 ? Crypto::from_base64( $hyp_b64 ) : null;
			$orig_jumd = is_string( $extracted['orig_jumd'] ?? null ) ? $extracted['orig_jumd'] : '';
			$raw_list  = is_array( $extracted['orig_manifests'] ?? null ) ? $extracted['orig_manifests'] : array();
			$orig_list = array_values( array_filter( $raw_list, 'is_string' ) );
			if ( ! is_string( $hyp_box ) || ! C2paStore::has_signed_manifest( $hyp_box ) || '' === $orig_jumd || array() === $orig_list || count( $orig_list ) !== count( $raw_list ) ) {
				return null;
			}
			$embeddable = C2paManifestExtractor::format_embeddable( $mime, C2paManifestExtractor::combine_store( $orig_jumd, $orig_list, $hyp_box ) );
			return is_string( $embeddable ) && '' !== $embeddable ? array( $embeddable, $hyp_box ) : null;
		}
		$b64     = self::string_field( $response, 'embeddable_b64' );
		$decoded = '' !== $b64 ? Crypto::from_base64( $b64 ) : null;
		return is_string( $decoded ) && '' !== $decoded ? array( $decoded, null ) : null;
	}

	/**
	 * @param SigningContext               $context
	 * @param array{0: string, 1: ?string} $meta
	 */
	private static function stage_verify_and_swap( array $context, string $out, array $meta ): bool {
		[ $out_hash, $hyp_box ] = $meta;
		$target                 = $context['target_path'];
		$stage                  = C2paStore::temp_path_for( $target );
		try {
			$ok = C2paStore::write_verified_temp( $stage, $out ) && C2paStore::verify_staged_output(
				$stage,
				array(
					'prepared'         => $context['prepared'],
					'extracted'        => $context['extracted'],
					'expected_sha256'  => $out_hash,
					'expected_size'    => strlen( $out ),
					'expected_hyp_box' => $hyp_box,
				)
			);
			if ( ! $ok ) {
				return false;
			}
			$lock = C2paStore::with_lock(
				'embed-swap',
				$target,
				static fn (): bool => self::swap_if_unchanged( $context, $stage, $out_hash )
			);
			return true === $lock['value'];
		} finally {
			C2paStore::delete_temp( $stage );
		}
	}

	/**
	 * @param SigningContext $context
	 */
	private static function swap_if_unchanged( array $context, string $stage, string $out_hash ): bool {
		$target = $context['target_path'];
		if ( ! is_file( $target ) || hash_file( 'sha256', $target ) !== $context['target_hash'] ) {
			return false;
		}
		if ( '' !== $context['att_hash'] && ( ! is_file( $context['original_path'] ) || hash_file( 'sha256', $context['original_path'] ) !== $context['att_hash'] ) ) {
			return false;
		}
		if ( ! LocalFiles::replace( $stage, $target ) ) {
			return false;
		}
		clearstatcache( true, $target );
		return is_file( $target ) && hash_file( 'sha256', $target ) === $out_hash;
	}

	/**
	 * @param array{0: string, 1: int} $spec
	 */
	private static function build_spliced_bytes( string $raw, string $embeddable, array $spec ): ?string {
		[ $mime, $insert_offset ] = $spec;
		if ( 'image/jpeg' === $mime || 'image/png' === $mime ) {
			return $insert_offset <= strlen( $raw ) ? substr( $raw, 0, $insert_offset ) . $embeddable . substr( $raw, $insert_offset ) : null;
		}
		if ( 'image/webp' !== $mime || 'RIFF' !== substr( $raw, 0, 4 ) || 'WEBP' !== substr( $raw, 8, 4 ) ) {
			return null;
		}
		$padded = ( 0 !== strlen( $raw ) % 2 ) ? $raw . "\x00" : $raw;
		if ( strlen( $padded ) !== $insert_offset ) {
			return null;
		}
		$out = $padded . $embeddable;
		return substr( $out, 0, 4 ) . pack( 'V', strlen( $out ) - 8 ) . substr( $out, 8 );
	}

	public static function persist_validation( int $attachment_id, mixed $val ): void {
		if ( ! is_array( $val ) || ! is_string( $val['validation_state'] ?? null ) ) {
			return;
		}
		$provenance = AttachmentState::provenance( $attachment_id )->with_validation(
			$val['validation_state'],
			is_array( $val['validation_codes'] ?? null ) ? $val['validation_codes'] : array(),
			is_string( $val['signer'] ?? null ) ? $val['signer'] : null,
			is_string( $val['active_generator'] ?? null ) ? $val['active_generator'] : null,
			is_numeric( $val['chain_length'] ?? null ) ? (int) $val['chain_length'] : null
		);
		AttachmentState::save_provenance( $attachment_id, $provenance );
	}

	private static function atomic_write( string $path, string $bytes, string $expected_before_hash ): bool {
		$temp     = C2paStore::temp_path_for( $path );
		$out_hash = hash( 'sha256', $bytes );
		$spec     = array( $temp, $expected_before_hash, $out_hash );
		try {
			if ( ! C2paStore::write_verified_temp( $temp, $bytes ) ) {
				return false;
			}
			$lock = C2paStore::with_lock(
				'embed-swap',
				$path,
				static fn (): bool => self::replace_verified( $path, $spec )
			);
			return true === $lock['value'];
		} finally {
			C2paStore::delete_temp( $temp );
		}
	}

	/**
	 * @param array{0: string, 1: string, 2: string} $spec
	 */
	private static function replace_verified( string $path, array $spec ): bool {
		[ $temp, $expected_before_hash, $out_hash ] = $spec;
		if ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== $expected_before_hash || ! LocalFiles::replace( $temp, $path ) ) {
			return false;
		}
		clearstatcache( true, $path );
		return is_file( $path ) && hash_file( 'sha256', $path ) === $out_hash;
	}

	public static function declarations_enabled(): bool {
		$state = Connection::state();
		return (bool) Settings::get( 'signed_c2pa_declaration' ) && ( $state->is_usable() || ConnectionState::Disconnected === $state );
	}

	private static function declarant_role(): string {
		$raw  = Settings::get( 'declarant_role' );
		$role = is_string( $raw ) ? $raw : Settings::DECLARANT_CREATOR;
		return in_array( $role, Settings::DECLARANT_ROLES, true ) ? $role : Settings::DECLARANT_CREATOR;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function string_field( array $data, string $key ): string {
		$val = $data[ $key ] ?? '';
		return is_string( $val ) ? $val : '';
	}
}
