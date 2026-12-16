<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Connection\Connection;

enum AiProtection: string {

	case Off      = 'off';
	case Pictures = 'pictures';
	case Site     = 'site';

	public static function current(): self {
		return Connection::effective_account()->can( 'protect' )
			? self::from( ProtectionService::current()['training'] ?? self::Off->value )
			: self::Off;
	}

	/** @return list<string> */
	public static function values(): array {
		return array_map( static fn ( self $mode ): string => $mode->value, self::cases() );
	}

	public function reserves_images(): bool {
		return self::Off !== $this;
	}
}
