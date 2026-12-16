<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Media\OriginalBackup;

final class LabelState {

	/**
	 * @param array<string, mixed> $placement
	 */
	public function __construct(
		public readonly LabelKind $kind,
		public readonly array $placement,
		public readonly OriginalBackup $backup,
		public readonly WatermarkResult $watermark,
		public readonly bool $metadata = false,
		public readonly int $applied_at = 0,
		public readonly string $output_hash = '',
		private readonly bool $signed = false
	) {}

	/**
	 * @param array<int|string, mixed> $data
	 */
	public static function from_array( array $data, WatermarkResult $watermark, bool $signed ): ?self {
		$raw_kind = $data['kind'] ?? '';
		$kind     = is_string( $raw_kind ) ? LabelKind::tryFrom( $raw_kind ) : null;
		if ( null === $kind || LabelStatus::Applied->value !== ( $data['status'] ?? '' ) ) {
			return null;
		}
		$raw_applied_at = $data['applied_at'] ?? 0;
		$applied_at     = is_int( $raw_applied_at ) ? $raw_applied_at : ( is_numeric( $raw_applied_at ) ? (int) $raw_applied_at : 0 );
		$output_hash    = is_string( $data['output_hash'] ?? null ) ? $data['output_hash'] : '';
		return new self(
			$kind,
			self::string_map( $data['placement'] ?? null ),
			OriginalBackup::from_array( $data ),
			$watermark,
			! empty( $data['metadata'] ),
			$applied_at,
			$output_hash,
			$signed
		);
	}

	public function with_output_hash( string $output_hash ): self {
		return new self( $this->kind, $this->placement, $this->backup, $this->watermark, $this->metadata, $this->applied_at, $output_hash, $this->signed );
	}

	/**
	 * @return array{metadata: bool, watermark: bool, c2pa: bool}
	 */
	public function badge_layers(): array {
		$written = WatermarkStatus::Applied === $this->watermark->status;
		return array(
			'metadata'  => true,
			'watermark' => $written,
			'c2pa'      => $this->signed,
		);
	}

	public function is_same_copy( ?self $other ): bool {
		return null !== $other
			&& $other->kind === $this->kind
			&& $other->output_hash === $this->output_hash
			&& ( $other->placement['verified_pill'] ?? null ) === ( $this->placement['verified_pill'] ?? null );
	}

	public function hash(): string {
		return $this->backup->hash;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array_merge(
			$this->backup->to_array(),
			array(
				'status'      => LabelStatus::Applied->value,
				'kind'        => $this->kind->value,
				'placement'   => $this->placement,
				'metadata'    => $this->metadata,
				'applied_at'  => $this->applied_at,
				'output_hash' => $this->output_hash,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function string_map( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
