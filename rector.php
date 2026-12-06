<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

/*
 * Rector keeps the code modern for the action's minimum PHP (8.1, see composer.json)
 * and catches dead code and quality issues. CI runs it in dry-run mode, so any
 * change it would make fails the check.
 *
 *   composer rector:check   show what would change
 *   composer rector         apply the changes
 */
return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/bin',
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/rector.php',
    ])
    ->withSkip([
        __DIR__ . '/tests/fixtures',
        __DIR__ . '/tests/snapshots',
    ])
    // Reads "php": ">=8.1" from composer.json, so it never suggests syntax newer than 8.1.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        earlyReturn: true,
        phpunitCodeQuality: true,
    )
    ->withImportNames(importShortClasses: false, removeUnusedImports: true);
