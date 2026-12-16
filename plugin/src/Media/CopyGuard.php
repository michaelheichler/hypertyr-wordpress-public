<?php

declare(strict_types=1);

namespace Hypertyr\Media;

final class CopyGuard {

	public function __construct( private readonly CopySigning $run, private readonly string $path, private readonly string $before ) {}

	public function before_site_check(): bool {
		return $this->allows( true );
	}

	public function before_transfer(): bool {
		return $this->allows( true );
	}

	public function before_install(): void {
		$this->allows( false );
	}

	private function allows( bool $transfer ): bool {
		$this->run->assert_unchanged( $this->path, $this->before );
		return ! $transfer || $this->run->may_transfer();
	}
}
