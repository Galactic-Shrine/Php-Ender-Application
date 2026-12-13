<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\DependencyInjection\Container;

final class ServiceLoader
{
    public static function Load(array $Definitions, Container $Services, Configuration $Configuration): void
    {
        foreach ($Definitions as $Id => $Definition) {
            $Services->Factory($Id, static function (Container $Container) use ($Definition, $Configuration): mixed {
                $Arguments = array_map(static fn ($Value) => self::Argument($Value, $Container, $Configuration), $Definition['arguments'] ?? []);
                if (isset($Definition['factory'])) {
                    [$Target, $Method] = $Definition['factory'];
                    if (str_starts_with($Target, '@')) { $Target = $Container->Get(substr($Target, 1)); }
                    if (!is_callable([$Target, $Method])) {
                        throw ExceptionMessages::Attach(
                            new \RuntimeException('Configured service factory is not callable.'),
                            'ender.config.service_factory_unavailable',
                        );
                    }
                    return ([$Target, $Method])(...$Arguments);
                }
                $Class = $Definition['class'];
                return new $Class(...$Arguments);
            }, $Definition['shared'] ?? true, $Definition['class'] ?? null);
        }
    }

    private static function Argument(mixed $Value, Container $Services, Configuration $Configuration): mixed
    {
        if (is_array($Value)) {
            if (count($Value) === 1) {
                if (isset($Value['service']) && is_string($Value['service'])) { return $Services->Get($Value['service']); }
                if (isset($Value['provider']) && is_string($Value['provider'])) { return static fn () => $Services->Get($Value['provider']); }
                if (isset($Value['parameter']) && is_string($Value['parameter'])) { return $Configuration->Get($Value['parameter']); }
            }
            return array_map(static fn ($Item) => self::Argument($Item, $Services, $Configuration), $Value);
        }
        return $Configuration->Resolve($Value);
    }
}
