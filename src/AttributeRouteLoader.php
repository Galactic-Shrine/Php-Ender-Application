<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Routing\Attribute\Route;

/** Reflects explicitly registered controllers without constructing services or scanning directories. */
final class AttributeRouteLoader
{
    public static function Discover(Configuration $Configuration, array $Definitions, Container $Services): array
    {
        $Controllers = $Configuration->Get('framework.controllers', []);
        if (!is_array($Controllers)) { throw new \InvalidArgumentException('framework.controllers must be a list of service classes or a service-to-class map.'); }
        $Routes = [];
        foreach ($Controllers as $Id => $Class) {
            if (!is_string($Class) || $Class === '') { throw new \InvalidArgumentException('Invalid attribute controller class.'); }
            $Service = is_int($Id) ? $Class : $Id;
            $Class = $Definitions['services'][$Service]['class'] ?? $Class;
            if (!is_string($Class) || !class_exists($Class) || !$Services->Has($Service)) {
                throw new \InvalidArgumentException('Attribute controller requires a registered service and an existing class: ' . $Service);
            }
            $Reflection = new \ReflectionClass($Class);
            if ($Reflection->isAbstract()) { throw new \InvalidArgumentException('Attribute controller must be concrete.'); }
            foreach ($Reflection->getMethods() as $Method) {
                foreach ($Method->getAttributes(Route::class) as $Attribute) {
                    if (!$Method->isPublic() || $Method->isStatic() || $Method->isConstructor() || $Method->isDestructor()) {
                        throw new \InvalidArgumentException('Route attributes require public instance actions.');
                    }
                    $Route = $Attribute->newInstance();
                    if (isset($Routes[$Route->name])) { throw new \InvalidArgumentException('Duplicate attribute route name: ' . $Route->name); }
                    $Routes[$Route->name] = ['path' => $Route->path, 'methods' => $Route->methods,
                        'controller' => [$Service, $Method->getName()]];
                }
            }
        }
        return $Routes;
    }
}
