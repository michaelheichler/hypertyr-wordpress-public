<?php

declare(strict_types=1);

namespace Hypertyr\Label;

// Because a newer Label write must win over a rebuild that started before it.
final class CopyChanged extends \RuntimeException {}
