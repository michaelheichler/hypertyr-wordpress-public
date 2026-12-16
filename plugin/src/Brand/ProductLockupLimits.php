<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupLimits {

	public const LEGACY_SCHEMA_VERSION          = 1;
	public const SCHEMA_VERSION                 = 2;
	public const MIN_JSON_BYTES                 = 1;
	public const MAX_JSON_BYTES                 = 8192;
	public const MIN_FRAME_BYTES                = 69;
	public const MAX_FRAME_BYTES                = 8260;
	public const MIN_BUNDLE_BYTES               = 138;
	public const MAX_BUNDLE_BYTES               = 8462472;
	public const MAX_PATH_BYTES                 = 4096;
	public const CERT_PATH_COUNT                = 4;
	public const MARK_PATH_COUNT                = 4;
	public const PROTECT_PATH_COUNT             = 7;
	public const TOTAL_PATH_COUNT               = 15;
	public const RELEASE_CANONICAL_PATHS_LENGTH = 3549;
	public const RELEASE_CANONICAL_PATHS_SHA256 = '9aa883fa1eb8203da758c373b6a22d5ff6f41f122e6fd708c1c163b1ee34627d';
	public const RELEASE_DETECT_INLINE_LENGTH   = 358;
	public const RELEASE_DETECT_INLINE_SHA256   = '849eb2b1839415c0cd3451273cd397934e6d19715ac9b88fc04f13e8061339e8';
}
