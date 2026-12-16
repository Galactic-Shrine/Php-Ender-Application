<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Routing\Router;

final class RouteLoader
{
    public static function Load(ConfigurationLoader $Loader, Configuration $Configuration, Router $Router, Container $Services, array $Discovered = []): void
    {
        $Definitions = $Loader->Definitions();
        $Routes = AttributeRouteLoader::Discover($Configuration, $Definitions, $Services);
        $Activations = [];
        foreach ($Definitions['routes'] as $Name => $Route) {
            if (array_keys($Route) === ['enabled']) {
                $Activations[$Name] = $Route['enabled'];
                continue;
            }
            if (isset($Routes[$Name])) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Route name is declared in both configuration and attributes: ' . $Name),
                    'ender.routing.name_conflict',
                );
            }
            $Routes[$Name] = $Route;
        }
        $Automatic = AttributeRouteLoader::DiscoverAutomatic($Discovered, $Routes);
        $Routes += $Automatic;
        foreach ($Activations as $Name => $Enabled) {
            if (!isset($Routes[$Name])) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Activation references an unknown attribute route: ' . $Name),
                    'ender.routing.activation_target_missing',
                );
            }
            $Routes[$Name]['enabled'] = $Enabled;
        }
        if (array_key_exists('multisite', $Definitions['parameters'])) {
            $Routes = $Services->Get(SiteRouting::class)->Filter($Routes);
        }
        $Endpoints = [];
        foreach ($Routes as $Name => $Route) {
            if (($Route['enabled'] ?? true) === false) { continue; }
            $Path = $Configuration->Resolve($Route['path']);
            $Pattern = preg_replace('/\{[A-Za-z_][A-Za-z0-9_]*\}/', '{}', $Path);
            $Methods = [];
            foreach ($Route['methods'] ?? ['GET'] as $Verb) {
                $Endpoint = $Verb . ' ' . $Pattern;
                if (isset($Endpoints[$Endpoint]) && $Endpoints[$Endpoint] !== $Name) {
                    if (isset($Automatic[$Name]) && !isset($Automatic[$Endpoints[$Endpoint]])) { continue; }
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Conflicting route endpoints: ' . $Endpoints[$Endpoint] . ' and ' . $Name),
                        'ender.routing.endpoint_conflict',
                    );
                }
                $Endpoints[$Endpoint] = $Name;
                $Methods[] = $Verb;
            }
            $Routes[$Name]['path'] = $Path;
            $Routes[$Name]['methods'] = $Methods;
        }
        foreach ($Routes as $Name => $Route) {
            if (($Route['enabled'] ?? true) === false || $Route['methods'] === []) { continue; }
            [$Service, $Method] = $Route['controller'];
            $ByType = isset($Automatic[$Name]);
            $Router->Add($Route['methods'], $Route['path'],
                static function ($Request, array $Parameters) use ($Services, $Service, $Method, $Configuration, $ByType) {
                    $Controller = $ByType && !$Services->Has($Service)
                        ? $Services->GetByType($Service)
                        : $Services->Get($Service);
                    if ($Controller instanceof \GalacticShrine\Ender\FrameworkBundle\Controller\AbstractController) {
                        return (new \GalacticShrine\Ender\FrameworkBundle\Controller\ControllerInvoker($Services, $Configuration->Get(...)))
                            ->Invoke($Controller, $Method, $Request, $Parameters);
                    }
                    return $Controller->$Method($Request, $Parameters);
                }, $Name);
        }
    }
}
