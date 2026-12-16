<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\LabelService;
use Hypertyr\Media\AttachmentState;

final class BulkChecks {

	public function __construct(
		private readonly LabelService $labels,
		private readonly CheckService $tests
	) {}

	public static function create(): self {
		return new self( LabelService::create(), CheckService::create() );
	}

	/**
	 * @param array<int|string, int|string> $attachment_ids
	 * @return array{queued: int, skipped: int}
	 */
	public function queue( array $attachment_ids ): array {
		$testable = array();
		foreach ( array_map( 'intval', $attachment_ids ) as $attachment_id ) {
			$kind = $this->label_kind( $attachment_id );
			if ( null === $kind ) {
				continue;
			}
			if ( null === AttachmentState::applied_kind( $attachment_id ) ) {
				Jobs::queue_labels( array( $attachment_id ), $kind );
			}
			$testable[] = $attachment_id;
		}
		return array(
			'queued'  => Jobs::queue_tests( $testable ),
			'skipped' => count( $attachment_ids ) - count( $testable ),
		);
	}

	public function run( int $attachment_id ): void {
		$kind = $this->label_kind( $attachment_id );
		if ( null === $kind ) {
			return;
		}
		$this->labels->apply_if_needed( $attachment_id, $kind );
		$this->tests->start( $attachment_id );
	}

	private function label_kind( int $attachment_id ): ?LabelKind {
		return AttachmentState::label_state( $attachment_id )->kind
			?? AttachmentState::provenance( $attachment_id )->suggested_kind();
	}
}
