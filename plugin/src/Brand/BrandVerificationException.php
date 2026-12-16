<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class BrandVerificationException extends \RuntimeException {

	public const CRYPTO_UNAVAILABLE   = 'crypto_unavailable';
	public const DECODER_UNAVAILABLE  = 'decoder_unavailable';
	public const INVALID_SOURCE       = 'invalid_source';
	public const INVALID_DESTINATION  = 'invalid_destination';
	public const INVALID_HEADER       = 'invalid_header';
	public const UNKNOWN_KEY          = 'unknown_key';
	public const REVOKED_KEY          = 'revoked_key';
	public const INVALID_SIGNATURE    = 'invalid_signature';
	public const INVALID_MANIFEST     = 'invalid_manifest';
	public const UNSUPPORTED_SCHEMA   = 'unsupported_schema';
	public const INCOMPATIBLE_PLUGIN  = 'incompatible_plugin';
	public const INVALID_ASSET_PATH   = 'invalid_asset_path';
	public const INCOMPLETE_PACK      = 'incomplete_pack';
	public const PAYLOAD_MISMATCH     = 'payload_mismatch';
	public const INVALID_SVG          = 'invalid_svg';
	public const INVALID_IMAGE        = 'invalid_image';
	public const INVALID_JSON_ASSET   = 'invalid_json_asset';
	public const WRITE_FAILED         = 'write_failed';
	public const REPLAY_DETECTED      = 'replay_detected';
	public const SERIAL_CONFLICT      = 'serial_conflict';
	public const LOCK_CONTENTION      = 'lock_contention';
	public const ROLLBACK_UNAVAILABLE = 'rollback_unavailable';
	public const NOT_ACTIVATED        = 'not_activated';
	public const PIN_NOT_FOUND        = 'pin_not_found';
	public const STATE_CORRUPT        = 'state_corrupt';
	public const INTEGRITY_FAILED     = 'integrity_failed';
	public const SITE_MISMATCH        = 'site_mismatch';

	public function __construct(
		private readonly string $error_code,
		string $message
	) {
		parent::__construct( $message );
	}

	public function error_code(): string {
		return $this->error_code;
	}
}
