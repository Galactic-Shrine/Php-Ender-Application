<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Routing\Router;

final class RouteLoader
{
    public static function Load(ConfigurationLoader $Loader, Configuration $Configuration, Router $Router, Container $Services): void
    {
        $Root = $Configuration->ProjectDirectory . '/config';
        $Files = [$Loader->Select($Root . '/routes'), ...$Loader->Files($Root . '/routes'),
            ...$Loader->Files($Root . '/routes/' . $Configuration->Environment)];
        foreach (array_filter($Files) as $File) {
            $Routes = $Loader->Read($File);
            if (!is_array($Routes)) { throw new \UnexpectedValueException('Routes require a map.'); }
            foreach ($Routes as $Name => $Route) {
                if (!is_array($Route) || !is_string($Route['path'] ?? null)
                    || !is_array($Route['controller'] ?? null) || count($Route['controller']) !== 2
                    || !is_string($Route['controller'][0]) || !is_string($Route['controller'][1])) {
                    throw new \UnexpectedValueException('Route requires path and [service, method].');
                }
                [$Service, $Method] = $Route['controller'];
                $Router->Add($Route['methods'] ?? ['GET'], $Route['path'],
                    static fn ($Request, array $Parameters) => $Services->Get($Service)->$Method($Request, $Parameters), $Name);
            }
        }
    }
}
