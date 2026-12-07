<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Routing\Router;

final class RouteLoader
{
    public static function Load(ConfigurationLoader $Loader, Configuration $Configuration, Router $Router, Container $Services): void
    {
        $Definitions = $Loader->Definitions();
        $Routes = AttributeRouteLoader::Discover($Configuration, $Definitions, $Services);
        foreach ($Definitions['routes'] as $Name => $Route) {
            if (array_keys($Route) === ['enabled']) {
                if (!isset($Routes[$Name])) { throw new \InvalidArgumentException('Activation references an unknown attribute route: ' . $Name); }
                $Routes[$Name]['enabled'] = $Route['enabled'];
            } else {
                if (isset($Routes[$Name])) { throw new \InvalidArgumentException('Route name is declared in both configuration and attributes: ' . $Name); }
                $Routes[$Name] = $Route;
            }
        }
        $Endpoints = [];
        foreach ($Routes as $Name => $Route) {
            if (($Route['enabled'] ?? true) === false) { continue; }
            $Path = $Configuration->Resolve($Route['path']);
            $Pattern = preg_replace('/\{[A-Za-z_][A-Za-z0-9_]*\}/', '{}', $Path);
            foreach ($Route['methods'] ?? ['GET'] as $Verb) {
                $Endpoint = $Verb . ' ' . $Pattern;
                if (isset($Endpoints[$Endpoint]) && $Endpoints[$Endpoint] !== $Name) {
                    throw new \InvalidArgumentException('Conflicting route endpoints: ' . $Endpoints[$Endpoint] . ' and ' . $Name);
                }
                $Endpoints[$Endpoint] = $Name;
            }
        }
        foreach ($Routes as $Name => $Route) {
            if (($Route['enabled'] ?? true) === false) { continue; }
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
