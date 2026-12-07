<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

/*
 * Rector keeps the code modern for the action's minimum PHP (8.1, see composer.json)
 * and catches dead code and quality issues. It is not a CI check (a new Rector
 * release would otherwise fail unrelated pull requests); run it now and then.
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
    // Reads "php": ">=8.3" from composer.json, the version action.yml runs.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        phpunitCodeQuality: true,
    )
    ->withImportNames(importShortClasses: false, removeUnusedImports: true);
