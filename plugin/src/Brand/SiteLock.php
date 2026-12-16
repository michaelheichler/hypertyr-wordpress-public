<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

interface SiteLock {

	public function acquire( int $site_id, int $ttl_seconds ): ?string;

	public function is_held_by( int $site_id, string $token ): bool;

	public function release( int $site_id, string $token ): void;
}
