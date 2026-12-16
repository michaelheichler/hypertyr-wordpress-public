<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

interface SiteStateStore {

	public function read_snapshot( int $site_id ): StateSnapshot;

	public function commit_under_lock( StateSnapshot $expected, SiteBrandState $next, string $lock_token ): void;

	public function delete_under_lock( int $site_id, string $lock_token ): void;
}
