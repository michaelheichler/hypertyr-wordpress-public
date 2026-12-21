<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Jobs\Jobs;
use Hypertyr\Support\ImageWorkspace;
use Hypertyr\Support\LocalFiles;

// Because a worker killed inside LocalFiles::replace() leaves its journal entry, the daily heartbeat finishes that swap.
final class AsideRepair {

	public const LEASE_SECONDS = 15 * MINUTE_IN_SECONDS;
	public const BATCH         = 50;

	public static function register(): void {
		add_action( Jobs::HEARTBEAT, array( self::class, 'run' ) );
	}

	public static function run(): void {
		ImageWorkspace::cleanup();
		LocalFiles::recover_stale( time() - self::LEASE_SECONDS, self::BATCH );
	}
}
