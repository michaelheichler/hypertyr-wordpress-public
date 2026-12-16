<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class PngChunk {

	public function __construct(
		public readonly string $type,
		public readonly string $data
	) {}

	public function is_xmp( string $keyword ): bool {
		return 'iTXt' === $this->type && str_starts_with( $this->data, $keyword . "\0" );
	}
}
