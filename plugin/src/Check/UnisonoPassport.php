<?php

declare(strict_types=1);

namespace Hypertyr\Check;

/**
 * @phpstan-type FileJourney array{code: string, text_de: string, text_en: string, declared_actor: ?string}
 * @phpstan-type VerdictCompass array{kind: string, kicker_de: ?string, kicker_en: ?string, headline_de: ?string, headline_en: ?string, body_de: ?string, body_en: ?string, guidance_de: ?string, guidance_en: ?string}
 * @phpstan-type PassportItem array{key: string, order: int, label_de: string, label_en: string, state: string, state_label_de: string, state_label_en: string, missing_measurement?: true}
 * @phpstan-type ExtractedPassport array{file_journey: FileJourney|null, verdict_compass: VerdictCompass|null, passport: list<PassportItem>|null}
 */
final class UnisonoPassport {

	private const JOURNEY_CODES = array(
		'c2pa_ai_declared',
		'c2pa_authentic_declared',
		'c2pa_present',
		'camera_native_exif',
		'editor_export',
		'compressed_or_resized',
		'neutral_absent',
	);

	private const COMPASS_KINDS = array(
		'aligned_authentic',
		'aligned_synthetic',
		'mixed_localized',
		'mixed',
		'diffuse',
	);

	private const PASSPORT_KEYS = array(
		'optics',
		'spectral',
		'photon_noise',
		'gabor_phase',
		'splice_grid',
		'bitstream_provenance',
	);

	private const PASSPORT_STATES = array(
		'natural',
		'softened',
		'inconsistent',
		'declared_ai',
		'neutral',
	);

	private static function text( mixed $value, int $max = 320 ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$stripped = wp_strip_all_tags( $value );
		$clean    = trim( (string) preg_replace( '/\s+/', ' ', $stripped ) );
		if ( '' === $clean ) {
			return null;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, $max ) : substr( $clean, 0, $max );
	}

	private const JOURNEY_COPY = array(
		'c2pa_ai_declared'        => array(
			'de' => 'C2PA-Herkunftsnachweis vorhanden: als mit KI erstellt oder bearbeitet deklariert.',
			'en' => 'C2PA provenance present: declared as AI-generated or AI-edited.',
		),
		'c2pa_authentic_declared' => array(
			'de' => 'C2PA-Herkunftsnachweis vorhanden: Aufnahme- oder Bearbeitungshistorie eingebettet.',
			'en' => 'C2PA provenance present: capture or editing history embedded.',
		),
		'c2pa_present'            => array(
			'de' => 'C2PA-Herkunftsnachweis in der Originaldatei vorhanden.',
			'en' => 'C2PA provenance present in the original file.',
		),
		'camera_native_exif'      => array(
			'de' => 'Originale EXIF-Kameradaten erhalten.',
			'en' => 'Original camera EXIF metadata preserved.',
		),
		'editor_export'           => array(
			'de' => 'Aus einer Bildbearbeitungssoftware exportiert.',
			'en' => 'Exported from image editing software.',
		),
		'compressed_or_resized'   => array(
			'de' => 'Vor dem Upload komprimiert oder skaliert.',
			'en' => 'Compressed or downscaled before upload.',
		),
		'neutral_absent'          => array(
			'de' => 'Standard-Webdatei ohne erhaltene Metadaten.',
			'en' => 'Standard web file without preserved metadata.',
		),
	);

	/** @return FileJourney|null */
	public static function sanitize_file_journey( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$code = is_string( $raw['code'] ?? null ) ? $raw['code'] : '';
		if ( ! in_array( $code, self::JOURNEY_CODES, true ) ) {
			return null;
		}
		$text_de = self::text( $raw['text_de'] ?? null );
		$text_en = self::text( $raw['text_en'] ?? null );
		if ( null === $text_de && null === $text_en ) {
			return null;
		}
		$actor = self::text( $raw['declared_actor'] ?? null, 64 );
		if ( in_array( $code, array( 'c2pa_ai_declared', 'c2pa_authentic_declared', 'c2pa_present' ), true ) && null !== $actor ) {
			$text_de = sprintf( 'C2PA-Herkunftsnachweis vorhanden: %s.', $actor );
			$text_en = sprintf( 'C2PA provenance present: %s.', $actor );
		} else {
			$text_de = self::JOURNEY_COPY[ $code ]['de'];
			$text_en = self::JOURNEY_COPY[ $code ]['en'];
		}
		return array(
			'code'           => $code,
			'text_de'        => $text_de,
			'text_en'        => $text_en,
			'declared_actor' => $actor,
		);
	}

	/** @return VerdictCompass|null */
	public static function sanitize_verdict_compass( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$kind = is_string( $raw['kind'] ?? null ) ? $raw['kind'] : '';
		if ( ! in_array( $kind, self::COMPASS_KINDS, true ) ) {
			return null;
		}
		$headline_de = self::text( $raw['headline_de'] ?? null );
		$headline_en = self::text( $raw['headline_en'] ?? null );
		if ( null === $headline_de && null === $headline_en ) {
			return null;
		}
		return array(
			'kind'        => $kind,
			'kicker_de'   => self::text( $raw['kicker_de'] ?? null, 120 ),
			'kicker_en'   => self::text( $raw['kicker_en'] ?? null, 120 ),
			'headline_de' => $headline_de,
			'headline_en' => $headline_en,
			'body_de'     => self::text( $raw['body_de'] ?? null ),
			'body_en'     => self::text( $raw['body_en'] ?? null ),
			'guidance_de' => self::text( $raw['guidance_de'] ?? null ),
			'guidance_en' => self::text( $raw['guidance_en'] ?? null ),
		);
	}

	/** @return list<PassportItem>|null */
	public static function sanitize_passport( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$items = array();
		$seen  = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$key = is_string( $entry['key'] ?? null ) ? $entry['key'] : '';
			if ( ! in_array( $key, self::PASSPORT_KEYS, true ) || isset( $seen[ $key ] ) ) {
				continue;
			}
			$state = $entry['state'] ?? ( $entry['passport_state'] ?? '' );
			if ( ! is_string( $state ) || ! in_array( $state, self::PASSPORT_STATES, true ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$items[]      = self::passport_item( $entry, $key, $state, count( $items ) + 1 );
		}
		if ( array() === $items ) {
			return null;
		}
		usort( $items, static fn ( array $a, array $b ): int => $a['order'] <=> $b['order'] );
		return $items;
	}

	/**
	 * @param array<int|string, mixed> $entry
	 * @return PassportItem
	 */
	private static function passport_item( array $entry, string $key, string $state, int $position ): array {
		$order = is_numeric( $entry['order'] ?? null ) ? max( 1, min( 6, (int) $entry['order'] ) ) : $position;
		$item  = array(
			'key'            => $key,
			'order'          => $order,
			'label_de'       => self::text( $entry['label_de'] ?? null, 80 ) ?? $key,
			'label_en'       => self::text( $entry['label_en'] ?? null, 80 ) ?? $key,
			'state'          => $state,
			'state_label_de' => self::text( $entry['state_label_de'] ?? ( $entry['passport_label_de'] ?? null ), 40 ) ?? $state,
			'state_label_en' => self::text( $entry['state_label_en'] ?? ( $entry['passport_label_en'] ?? null ), 40 ) ?? $state,
		);
		if ( true === ( $entry['missing_measurement'] ?? null ) ) {
			$item['missing_measurement'] = true;
		}
		return $item;
	}

	/**
	 * @param array<int|string, mixed> $payload
	 * @return ExtractedPassport
	 */
	public static function extract( array $payload ): array {
		return array(
			'file_journey'    => self::sanitize_file_journey( $payload['file_journey'] ?? null ),
			'verdict_compass' => self::sanitize_verdict_compass( $payload['verdict_compass'] ?? null ),
			'passport'        => self::sanitize_passport( $payload['passport'] ?? ( $payload['checks'] ?? null ) ),
		);
	}
}
