<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Rights;
use Hypertyr\Check\ResultTier;
use Hypertyr\Media\AttachmentState;

// Because one Save in the Label panel renders the image once (owner ruling of 2026-11-23).
final class PanelSave {

	private const STORED = array( Authorship::CREATOR_META, Rights::META );

	/**
	 * @param array<string, mixed> $rights
	 */
	public function __construct(
		private readonly ?LabelRequest $label,
		private readonly ?int $size,
		private readonly ?string $creator,
		private readonly array $rights,
		private readonly bool $restore = false
	) {}

	public function is_empty(): bool {
		return ! $this->restore && null === $this->label && null === $this->size && null === $this->creator && array() === $this->rights;
	}

	// Because a refused Label must leave the credit as the owner last saved it.
	public function save( int $id, string $displayed = '' ): void {
		$check  = $this->restore || null !== $this->label ? \Hypertyr\Check\CheckIdentity::displayed( $id, $displayed ) : array();
		$before = self::snapshot( $id );
		try {
			$this->render( $id, $this->store_credit( $id ), $check );
		} catch ( \Throwable $error ) {
			self::restore( $id, $before );
			throw $error;
		}
	}

	private function store_credit( int $id ): bool {
		$changed = null !== $this->creator && Authorship::save_owner( $id, $this->creator );
		if ( array() === $this->rights ) {
			return $changed;
		}
		$flags  = array_flip( Rights::FLAGS );
		$before = array_intersect_key( Rights::of( $id ), $flags );
		$after  = array_intersect_key( Rights::update( $id, $this->rights ), $flags );
		return $changed || $before !== $after;
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	// Because the Label render reads the stored credit, the credit goes first and one render follows.
	private function render( int $id, bool $credit_changed, array $check ): void {
		if ( $this->restore ) {
			self::restore_official( $id, $this->shown_size( $id ), $check );
			return;
		}
		if ( null !== $this->label ) {
			$size = $this->shown_size( $id );
			ChosenLabels::create()->apply_from_panel( $id, null === $size ? $this->label : $this->label->with_size( $size ), $check );
			return;
		}
		$state = AttachmentState::fresh_label_state( $id );
		if ( null !== $this->size || ( $credit_changed && null !== $state ) ) {
			$raw_size = $state?->placement['size'] ?? Placement::SIZE_DEFAULT;
			$fallback = is_int( $raw_size ) ? $raw_size : ( is_numeric( $raw_size ) ? (int) $raw_size : Placement::SIZE_DEFAULT );
			LabelService::create()->resize( $id, $this->size ?? $fallback );
		}
	}

	// Because the panel shows the size of the current Label until the owner moves the slider.
	private function shown_size( int $id ): ?int {
		$current = AttachmentState::label_state( $id )?->placement['size'] ?? null;
		$parsed  = is_int( $current ) ? $current : ( is_numeric( $current ) ? (int) $current : null );
		return $this->size ?? $parsed;
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	// Because the official Label returns on the path the Result took, with the size the panel shows.
	private static function restore_official( int $id, ?int $size, array $check ): void {
		$choices = empty( $check['stale'] ) && null !== ResultTier::of( $check ) ? ResultTier::choices_for( $check ) : array();
		if ( 1 !== count( $choices ) ) {
			throw new LabelError( 'not_offered', esc_html__( 'This Result offers no hypertyr Label to restore.', 'hypertyr' ) );
		}
		$overrides = null === $size ? array() : array( 'size' => $size );
		if ( ResultTier::VERIFIED_PILL === $choices[0] ) {
			$check_id = is_string( $check['id'] ?? null ) ? $check['id'] : '';
			if ( '' === $check_id ) {
				throw new CopyChanged();
			}
			VerifiedPills::create()->certify_for_check( $id, $check_id, $overrides ) ?? throw new CopyChanged();
			return;
		}
		ChosenLabels::create()->apply_for_result( $id, LabelRequest::of( LabelKind::from( $choices[0] ), $overrides )->keeping_mislabel(), $check );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function snapshot( int $id ): array {
		$values = array();
		foreach ( self::STORED as $key ) {
			$values[ $key ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : null;
		}
		return $values;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private static function restore( int $id, array $values ): void {
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, $value );
			}
		}
		AttachmentState::forget_cached_meta( $id );
	}
}
