<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class JpegSegment {

	public const APP0  = 0xE0;
	public const APP1  = 0xE1;
	public const APP2  = 0xE2;
	public const APP13 = 0xED;
	private const MPF  = "MPF\0";

	public function __construct(
		public readonly int $marker,
		public readonly string $data
	) {}

	public function is_metadata(): bool {
		return in_array( $this->marker, array( self::APP1, self::APP2, self::APP13 ), true ) && ! $this->is_picture_index();
	}

	// Drop MPF because copied Ultra HDR files lack their gain map offsets.
	public function is_picture_index(): bool {
		return self::APP2 === $this->marker && str_starts_with( $this->data, self::MPF );
	}

	public function is_xmp(): bool {
		return self::APP1 === $this->marker && str_starts_with( $this->data, JpegSegments::XMP_HEADER );
	}
}
