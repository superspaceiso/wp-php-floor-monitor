<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/** A config, template or floor-source error. Fails the run before anything is written. */
final class ConfigException extends \RuntimeException
{
}
