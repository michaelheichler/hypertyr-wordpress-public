<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class PackLimits {

	public const SCHEMA_VERSION      = 1;
	public const HEADER_LENGTH_BYTES = 4;
	public const SIGNATURE_BYTES     = 64;
	public const PUBLIC_KEY_BYTES    = 32;
	public const MIN_MANIFEST_BYTES  = 1;
	public const MAX_MANIFEST_BYTES  = 65536;
	public const MIN_HEADER_BYTES    = 69;
	public const MAX_HEADER_BYTES    = 65604;
	public const MIN_PACK_BYTES      = 1;
	public const MAX_PACK_BYTES      = 8388608;
	public const MAX_FILE_BYTES      = 8454212;
	public const MIN_ASSETS          = 1;
	public const MAX_ASSETS          = 256;
	public const MIN_ASSET_BYTES     = 1;
	public const MAX_ASSET_BYTES     = 262144;
	public const MAX_ASSET_ID_BYTES  = 128;
	public const MIN_SERIAL          = 1;
	public const MAX_SERIAL          = 2147483647;
	public const MAX_VERSION_PART    = 65535;
	public const MAX_IMAGE_AXIS      = 4096;
	public const MAX_IMAGE_PIXELS    = 4194304;
}
