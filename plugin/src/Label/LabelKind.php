<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Check\CheckVerdict;
use Hypertyr\Config\Config;

enum LabelKind: string {

	case AiGenerated    = 'ai_generated';
	case AiModified     = 'ai_modified';
	case HumanGenerated = 'human_generated';

	/**
	 * @return list<string>
	 */
	public static function values(): array {
		return array_map( static fn ( self $kind ): string => $kind->value, self::cases() );
	}

	public function is_human(): bool {
		return self::HumanGenerated === $this;
	}

	public static function for_verdict( CheckVerdict $verdict ): self {
		return CheckVerdict::Synthetic === $verdict ? self::AiGenerated : self::HumanGenerated;
	}

	public function fits( CheckVerdict $verdict ): bool {
		return $this->is_human() === ( CheckVerdict::Authentic === $verdict );
	}

	// Because a DETECT Label takes the colour of the Result that chose it.
	public function detect_tone(): string {
		return match ( $this ) {
			self::AiGenerated => 'synthetic',
			self::AiModified => 'leaning_synthetic',
			self::HumanGenerated => 'leaning_authentic',
		};
	}

	public function title(): string {
		return match ( $this ) {
			self::AiGenerated => 'AI GENERATED',
			self::AiModified => 'AI MODIFIED',
			self::HumanGenerated => 'HUMAN CREATED',
		};
	}

	public function iptc_source_type(): ?string {
		return match ( $this ) {
			self::AiGenerated => 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia',
			self::AiModified => 'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia',
			default => null,
		};
	}

	public function disclosure_key(): string {
		return 'disclosure_' . $this->value;
	}

	// Because a paid Result is an assessment by hypertyr, while a declared Label is the publisher's claim.
	public function disclosure( bool $checked, string $title ): string {
		if ( ! $checked ) {
			return Config::text( $this->disclosure_key() );
		}
		/* translators:because word order varies, %s holds the words on the checked pill */
		return sprintf( __( '%s, checked by hypertyr', 'hypertyr' ), $title );
	}
}
