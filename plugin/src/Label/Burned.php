<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class Burned {

	public const PILL = 'pill';

	public function __construct(
		public readonly Placement $placement,
		public readonly Rect $box,
		public readonly Rect $image,
		public readonly ?CreditPlacement $credit = null,
		public readonly string $form = self::PILL
	) {}

	public function with_credit( ?CreditPlacement $credit ): self {
		return new self( $this->placement, $this->box, $this->image, $credit, $this->form );
	}

	/**
	 * @return array{left: float, top: float, width: float, height: float}|null
	 */
	public function credit_box(): ?array {
		return $this->credit?->box_percent( $this->image );
	}

	/**
	 * @return array{left: float, top: float, width: float, height: float, aspect: float}
	 */
	public function box_percent(): array {
		$scale = static fn ( int $part, int $whole ): float => round( 100 * $part / max( 1, $whole ), 3 );
		return array(
			'left'   => $scale( $this->box->x, $this->image->width ),
			'top'    => $scale( $this->box->y, $this->image->height ),
			'width'  => $scale( $this->box->width, $this->image->width ),
			'height' => $scale( $this->box->height, $this->image->height ),
			'aspect' => round( $this->image->width / max( 1, $this->image->height ), 4 ),
		);
	}
}
