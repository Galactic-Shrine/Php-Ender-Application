<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Routing\Router;

final class RouteLoader
{
    public static function Load(ConfigurationLoader $Loader, Configuration $Configuration, Router $Router, Container $Services): void
    {
        foreach ($Loader->Definitions()['routes'] as $Name => $Route) {
            [$Service, $Method] = $Route['controller'];
            $Router->Add($Route['methods'] ?? ['GET'], $Configuration->Resolve($Route['path']),
                static fn ($Request, array $Parameters) => $Services->Get($Service)->$Method($Request, $Parameters), $Name);
        }
    }
}