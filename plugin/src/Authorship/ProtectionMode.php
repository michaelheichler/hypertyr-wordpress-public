<?php

declare(strict_types=1);

namespace Hypertyr\Authorship;

use Hypertyr\Protect\ProtectionService;

enum ProtectionMode: string {

	case Open     = 'open';
	case Credited = 'credited';
	case Blocked  = 'blocked';

	public const DEFAULT = self::Open;

	public static function current(): self {
		return self::from( ProtectionService::current()['download'] ?? self::Open->value );
	}

	/** @return list<string> */
	public static function values(): array {
		return array_map( static fn ( self $mode ): string => $mode->value, self::cases() );
	}
}
