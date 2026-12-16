<?php

declare(strict_types=1);

namespace Hypertyr\Label;

enum WatermarkStatus: string {

	case Applied = 'applied';
	case Pending = 'pending';
	case Off     = 'off';
	case Failed  = 'failed';
}
