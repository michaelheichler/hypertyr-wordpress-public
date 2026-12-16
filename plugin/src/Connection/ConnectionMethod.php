<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

enum ConnectionMethod: string {

	case OAuth = 'oauth';
	case Key   = 'key';
}
