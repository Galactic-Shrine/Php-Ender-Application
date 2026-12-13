<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

/** MySQL JSON objects may reorder their keys; lists and scalar types must still match exactly. */
final class ConfigurationComparison
{
    public static function Equivalent(mixed $Left, mixed $Right): bool
    {
        if (!is_array($Left) || !is_array($Right)) { return $Left === $Right; }
        if (array_is_list($Left) !== array_is_list($Right) || count($Left) !== count($Right)) { return false; }
        foreach ($Left as $Key => $Value) {
            if (!array_key_exists($Key, $Right) || !self::Equivalent($Value, $Right[$Key])) { return false; }
        }
        return true;
    }
}
