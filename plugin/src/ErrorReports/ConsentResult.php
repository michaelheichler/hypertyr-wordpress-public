<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

// Because the backend rejects a report without records or text, empty stays local.
enum ConsentResult: string {
	case Sent    = 'sent';
	case Nothing = 'nothing';
	case Failed  = 'failed';
}
