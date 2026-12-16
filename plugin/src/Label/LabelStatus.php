<?php

declare(strict_types=1);

namespace Hypertyr\Label;

enum LabelStatus: string {

	case Applied  = 'applied';
	case Mislabel = 'mislabel';
}
