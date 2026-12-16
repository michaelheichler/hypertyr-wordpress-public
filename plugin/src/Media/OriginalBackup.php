<?php

declare(strict_types=1);

namespace Hypertyr\Media;

final class OriginalBackup {

	public function __construct(
		public readonly string $original,
		public readonly string $hash,
		public readonly string $source_name = ''
	) {}

	/**
	 * @param array<int|string, mixed> $data
	 */
	public static function from_array( array $data ): self {
		return new self(
			is_string( $data['original'] ?? null ) ? $data['original'] : '',
			is_string( $data['hash'] ?? null ) ? $data['hash'] : '',
			is_string( $data['source_name'] ?? null ) ? $data['source_name'] : ''
		);
	}

	/**
	 * @return array{original: string, hash: string, source_name?: string}
	 */
	public function to_array(): array {
		$data = array(
			'original' => $this->original,
			'hash'     => $this->hash,
		);
		if ( '' !== $this->source_name ) {
			$data['source_name'] = $this->source_name;
		}
		return $data;
	}
}
