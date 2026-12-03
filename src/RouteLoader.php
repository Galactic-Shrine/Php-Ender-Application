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
                static function ($Request, array $Parameters) use ($Services, $Service, $Method, $Configuration) {
                    $Controller = $Services->Get($Service);
                    if ($Controller instanceof \GalacticShrine\Ender\FrameworkBundle\Controller\AbstractController) {
                        return (new \GalacticShrine\Ender\FrameworkBundle\Controller\ControllerInvoker($Services, $Configuration->Get(...)))
                            ->Invoke($Controller, $Method, $Request, $Parameters);
                    }
                    return $Controller->$Method($Request, $Parameters);
                }, $Name);
        }
    }
}