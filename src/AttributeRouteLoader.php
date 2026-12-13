<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Routing\Attribute\Route;

/** Reflects routes without constructing controllers. */
final class AttributeRouteLoader
{
    public static function Discover(Configuration $Configuration, array $Definitions, Container $Services): array
    {
        $Controllers = $Configuration->Get('framework.controllers', []);
        if (!is_array($Controllers)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('framework.controllers must be a list of service classes or a service-to-class map.'),
                'ender.config.controllers_invalid',
            );
        }
        $Routes = [];
        foreach ($Controllers as $Id => $Class) {
            if (!is_string($Class) || $Class === '') {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Invalid attribute controller class.'),
                    'ender.config.controller_definition_invalid',
                );
            }
            $Service = is_int($Id) ? $Class : $Id;
            $Class = $Definitions['services'][$Service]['class'] ?? $Class;
            if (!is_string($Class) || !class_exists($Class) || !$Services->Has($Service)) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Attribute controller requires a registered service and an existing class: ' . $Service),
                    'ender.config.controller_definition_invalid',
                );
            }
            $Reflection = new \ReflectionClass($Class);
            if ($Reflection->isAbstract()) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Attribute controller must be concrete.'),
                    'ender.config.controller_definition_invalid',
                );
            }
            self::AddRoutes($Reflection, $Service, $Routes);
        }
        return $Routes;
    }

    /** @param array<class-string, \ReflectionClass> $Classes */
    public static function DiscoverAutomatic(array $Classes, array $ExplicitRoutes): array
    {
        $Routes = [];
        foreach ($Classes as $Class => $Reflection) {
            self::AddRoutes($Reflection, $Class, $Routes, $ExplicitRoutes);
        }
        return $Routes;
    }

    private static function AddRoutes(\ReflectionClass $Reflection, string $Service, array &$Routes, array $Overrides = []): void
    {
        foreach ($Reflection->getMethods() as $Method) {
            foreach ($Method->getAttributes(Route::class) as $Attribute) {
                $Route = $Attribute->newInstance();
                if (isset($Overrides[$Route->name])) { continue; }
                if (!$Method->isPublic() || $Method->isStatic() || $Method->isConstructor() || $Method->isDestructor()) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Route attributes require public instance actions.'),
                        'ender.config.controller_action_invalid',
                    );
                }
                if (isset($Routes[$Route->name])) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Duplicate attribute route name: ' . $Route->name),
                        'ender.routing.attribute_name_duplicate',
                    );
                }
                $Routes[$Route->name] = ['path' => $Route->path, 'methods' => $Route->methods,
                    'controller' => [$Service, $Method->getName()]];
            }
        }
    }
}
