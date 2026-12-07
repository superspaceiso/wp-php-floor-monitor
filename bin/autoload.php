<?php

/**
 * Class loading for the entry points. The action has no Composer dependencies,
 * so it doesn't need vendor/ at run time.
 */

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'WpPhpFloorMonitor\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
