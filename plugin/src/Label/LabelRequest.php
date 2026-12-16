<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Support\Settings;
use Hypertyr\Check\CheckVerdict;

final class LabelRequest {

	public function __construct(
		public readonly Placement $placement,
		public readonly bool $keep_mislabel = false,
		public readonly bool $owner_relabel = false,
		public readonly bool $refresh = false
	) {}

	/**
	 * @param array<string, mixed> $overrides
	 */
	public static function of( LabelKind $kind, array $overrides = array() ): self {
		return new self( Placement::from_array( Settings::placement( $kind, $overrides ) ) );
	}

	// Because a credit render repeats a settled Label and must not count as a new one.
	public function as_refresh(): self {
		return new self( $this->placement, $this->keep_mislabel, false, true );
	}

	public function with_verified_pill( CheckVerdict $verdict ): self {
		return new self( $this->placement->with_verified_pill( $verdict ), $this->keep_mislabel, $this->owner_relabel );
	}

	// Because the Label panel shows one size per image, a new kind keeps it.
	public function with_size( int $size ): self {
		$placement = Placement::from_array( array_merge( $this->placement->to_array(), array( 'size' => $size ) ) );
		return new self( $placement, $this->keep_mislabel, $this->owner_relabel, $this->refresh );
	}

	public function with_detect(): self {
		$placement = Placement::from_array( array_merge( $this->placement->to_array(), array( 'detect' => true ) ) );
		return new self( $placement, $this->keep_mislabel, $this->owner_relabel );
	}

	public function keeping_mislabel( bool $keep = true ): self {
		return new self( $this->placement, $keep, $this->owner_relabel );
	}

	public function as_owner_relabel(): self {
		return new self( $this->placement, $this->keep_mislabel, true );
	}

	public function is_verified_pill(): bool {
		return null !== $this->placement->verified_pill;
	}
}
