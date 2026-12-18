<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Check\ResultTier;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\Placement;

final class ResultName {

	// Because a checked Partly synthetic pill in Label words reads AI EDIT, while AI MODIFIED names only the declared Label (owner ruling 2026-12-18).
	public const AI_EDIT = 'AI EDIT';

	/**
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			ResultTier::Synthetic->value        => __( 'Synthetic', 'hypertyr' ),
			ResultTier::LeaningSynthetic->value => __( 'Partly synthetic', 'hypertyr' ),
			ResultTier::Diffuse->value          => __( 'Diffuse', 'hypertyr' ),
			ResultTier::LeaningAuthentic->value => __( 'Likely authentic', 'hypertyr' ),
			ResultTier::Authentic->value        => __( 'Authentic', 'hypertyr' ),
		);
	}

	public static function of( ResultTier $tier ): string {
		return self::all()[ $tier->value ];
	}

	// Because a checked pill in Result words names its Result.
	/**
	 * @return array<string, string>
	 */
	public static function checked_words(): array {
		$names = array_map( 'mb_strtoupper', self::all() );
		return array(
			LabelKind::HumanGenerated->value => $names[ ResultTier::Authentic->value ],
			LabelKind::AiModified->value     => $names[ ResultTier::LeaningSynthetic->value ],
			LabelKind::AiGenerated->value    => $names[ ResultTier::Synthetic->value ],
		);
	}

	public static function on_pill( Placement $placement ): string {
		if ( $placement->reads_label_words() ) {
			return $placement->worded_kind()->title();
		}
		if ( null !== $placement->verified_pill ) {
			return mb_strtoupper( self::all()[ $placement->verified_pill->value ] );
		}
		return self::checked_words()[ $placement->kind->value ];
	}

	public static function checked_title( Placement $placement ): string {
		if ( $placement->detect && LabelKind::AiModified === $placement->kind ) {
			return $placement->reads_label_words() ? self::AI_EDIT : self::checked_words()[ $placement->kind->value ];
		}
		return self::on_pill( $placement );
	}

	/**
	 * @return array{high: string, medium: string}
	 */
	public static function certainties(): array {
		return array(
			'high'   => __( 'High', 'hypertyr' ),
			'medium' => __( 'Medium', 'hypertyr' ),
		);
	}
}
