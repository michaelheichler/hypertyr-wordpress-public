<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

interface StageWriter {

	public function write( VerifiedPack $pack, string $staging_dir ): void;
}
