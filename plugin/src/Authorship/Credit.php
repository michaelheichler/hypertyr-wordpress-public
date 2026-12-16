<?php

declare(strict_types=1);

namespace Hypertyr\Authorship;

final class Credit {

	public function __construct(
		public readonly string $company,
		public readonly ?string $creator,
	) {}

	public function text(): string {
		return implode( ' · ', $this->lines() );
	}

	/** @return non-empty-list<string> */
	public function lines(): array {
		$lines = array( $this->company );
		if ( null !== $this->creator ) {
			$lines[] = $this->creator;
		}
		return $lines;
	}

	/** @return array{company: string, creator: ?string} */
	public function to_array(): array {
		return array(
			'company' => $this->company,
			'creator' => $this->creator,
		);
	}
}
