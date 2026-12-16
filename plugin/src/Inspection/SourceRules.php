<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Label\LabelKind;

final class SourceRules {

	// Include retired terms and empty because they must not flag AI content.
	private const HUMAN_OR_NEUTRAL = array(
		'digitalCapture',
		'computationalCapture',
		'negativeFilm',
		'positiveFilm',
		'print',
		'humanEdits',
		'minorHumanEdits',
		'compositeCapture',
		'screenCapture',
		'digitalCreation',
		'digitalArt',
		'dataDrivenMedia',
		'algorithmicallyEnhanced',
		'empty',
	);

	// Keep compositedWith... because C2PA Guidance shipped that spelling typo.
	private const COMPOSITE_AI = array(
		'compositeWithTrainedAlgorithmicMedia',
		'compositedWithTrainedAlgorithmicMedia',
		'compositeSynthetic',
	);

	public static function normalize( string $raw ): string {
		$trimmed = trim( rtrim( $raw, "/ \t\n\r\0\x0B" ) );
		if ( '' === $trimmed ) {
			return '';
		}
		if ( str_contains( $trimmed, '/' ) ) {
			$parts   = explode( '/', $trimmed );
			$trimmed = end( $parts );
		}
		if ( str_starts_with( $trimmed, 'c2pa.' ) ) {
			$trimmed = substr( $trimmed, 5 );
		}
		return trim( $trimmed );
	}

	public static function is_human_or_neutral( string $raw ): bool {
		$term = self::normalize( $raw );
		return '' === $term || in_array( $term, self::HUMAN_OR_NEUTRAL, true );
	}

	public static function is_composite_ai( string $raw ): bool {
		return in_array( self::normalize( $raw ), self::COMPOSITE_AI, true );
	}

	/**
	 * @param array<int|string, mixed> $raw_source_types
	 */
	public static function classify( array $raw_source_types ): ?LabelKind {
		$suggestion = null;
		foreach ( $raw_source_types as $raw ) {
			if ( ! is_string( $raw ) ) {
				continue;
			}
			$term = self::normalize( $raw );
			if ( in_array( $term, array( 'trainedAlgorithmicMedia', 'trainedAlgorithmicData' ), true ) ) {
				return LabelKind::AiGenerated;
			}
			if ( in_array( $term, self::COMPOSITE_AI, true ) ) {
				$suggestion = LabelKind::AiModified;
			}
		}
		return $suggestion;
	}
}
