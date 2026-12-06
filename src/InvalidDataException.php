<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/** WordPress.org returned data the monitor can't use. The run is marked invalid, not failed. */
final class InvalidDataException extends \RuntimeException
{
}
