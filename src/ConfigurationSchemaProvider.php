<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

interface ConfigurationSchemaProvider
{
    /** Additional package => [setting => string|bool|int|float|json, optionally prefixed with ?]. */
    public static function Packages(): array;
}
