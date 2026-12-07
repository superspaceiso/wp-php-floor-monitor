<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The state names and their labels. Watch::state() works out which applies.
 */
final class Rules
{
    public const string WATCHING = 'watching';
    public const string APPROACHING = 'approaching';
    public const string READY = 'ready';
    public const string CORE_DROPPED = 'core_dropped';
    public const string INVALID = 'invalid';

    public const string CEILING_NONE = 'none';
    public const string CEILING_EMERGING = 'ceiling_emerging';
    public const string CEILING_ADOPTED = 'ceiling_adopted';

    public const array LABELS = [
        self::WATCHING => 'Watching',
        self::APPROACHING => 'Approaching',
        self::READY => 'Ready',
        self::CORE_DROPPED => 'Core dropped',
        self::INVALID => 'No data',
        self::CEILING_NONE => 'Not yet seen',
        self::CEILING_EMERGING => 'Emerging',
        self::CEILING_ADOPTED => 'Adopted',
    ];
}
