<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class VerifiedProductLockups {

	public readonly string $json_sha256;
	public readonly string $frame_sha256;

	public function __construct(
		public readonly int $schema,
		public readonly int $serial,
		public readonly string $key_id,
		public readonly string $manifest_sha256,
		public readonly string $pack_sha256,
		public readonly ProductLockupPaths $paths,
		public readonly ProductLockupFrame $frame,
		public readonly ?string $detect_inline = null
	) {
		$this->json_sha256  = hash( 'sha256', $frame->json_bytes );
		$this->frame_sha256 = hash( 'sha256', $frame->frame_bytes );
	}

	public function frame_bytes(): string {
		return $this->frame->frame_bytes;
	}

	public function json_bytes(): string {
		return $this->frame->json_bytes;
	}

	public function signature(): string {
		return $this->frame->signature;
	}
}
