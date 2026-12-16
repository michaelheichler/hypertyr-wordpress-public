<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class QrCell {

	/**
	 * @param array<int|string, mixed> $geometry
	 */
	public function __construct( private readonly array $geometry ) {}

	public static function load( ImageIo $io, string $path ): self {
		return new self( $io->json( $path ) );
	}

	public function in( string $pill_key, Rect $pill ): Rect {
		$one  = $this->for_pill( $pill_key );
		$size = (int) round( $one['size'] * $pill->height );
		return new Rect(
			$pill->x + (int) round( $one['x'] * $pill->width ),
			$pill->y + (int) round( $one['y'] * $pill->height ),
			$size,
			$size
		);
	}

	public function pill_height_for( string $pill_key, int $cell_width ): int {
		return (int) ceil( $cell_width / $this->for_pill( $pill_key )['size'] );
	}

	public function padding( string $pill_key ): float {
		return $this->for_pill( $pill_key )['padding'];
	}

	/**
	 * @return array{x: float, y: float, size: float, padding: float}
	 */
	private function for_pill( string $pill_key ): array {
		$one = $this->geometry[ $pill_key ] ?? null;
		if ( ! is_array( $one ) || ! is_numeric( $one['x'] ?? null ) || ! is_numeric( $one['y'] ?? null ) || ! is_numeric( $one['size'] ?? null ) || ! is_numeric( $one['padding'] ?? null ) ) {
			throw RenderArtwork::missing();
		}
		return array(
			'x'       => (float) $one['x'],
			'y'       => (float) $one['y'],
			'size'    => (float) $one['size'],
			'padding' => (float) $one['padding'],
		);
	}
}
