<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

enum ConnectionState: string {

	case Disconnected  = 'disconnected';
	case Connected     = 'connected';
	case Grace         = 'grace';
	case Revoked       = 'revoked';
	case Expired       = 'expired';
	case KeyUnreadable = 'key_unreadable';

	public function is_usable(): bool {
		return self::Connected === $this || self::Grace === $this;
	}

	public function needs_reconnect(): bool {
		return self::Revoked === $this || self::KeyUnreadable === $this;
	}
}
