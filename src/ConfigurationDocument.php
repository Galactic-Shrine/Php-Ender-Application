<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Storage\DocumentCodec;

/** One atomic, data-only document contains every application configuration section. */
final class ConfigurationDocument
{
    private const SECTIONS = ['parameters', 'modules', 'services', 'commands', 'routes'];

    public static function Validate(array $Document): void
    {
        DocumentCodec::Encode($Document);
        if (($Document['schema'] ?? null) !== 1 || array_diff(array_keys($Document), ['schema', ...self::SECTIONS, 'environments', 'recipes'])) {
            throw new \InvalidArgumentException('Configuration requires schema 1 and known sections.');
        }
        foreach (self::SECTIONS as $Section) {
            if (!array_key_exists($Section, $Document)) { throw new \InvalidArgumentException('Missing configuration section: ' . $Section); }
        }
        if (!is_array($Document['recipes'] ?? [])) { throw new \InvalidArgumentException('Invalid recipe installation ledger.'); }
        self::CheckSections($Document);
        $Environments = $Document['environments'] ?? [];
        if (!is_array($Environments)) { throw new \InvalidArgumentException('Environments require a map.'); }
        foreach ($Environments as $Name => $Override) {
            if (!is_string($Name) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Name) !== 1
                || !is_array($Override) || array_diff(array_keys($Override), self::SECTIONS)) {
                throw new \InvalidArgumentException('Invalid environment configuration.');
            }
            self::CheckSections($Override);
        }
    }

    private static function CheckSections(array $Sections): void
    {
        foreach (self::SECTIONS as $Name) {
            if (array_key_exists($Name, $Sections) && !is_array($Sections[$Name])) {
                throw new \InvalidArgumentException('Configuration section must be an array: ' . $Name);
            }
        }
        foreach ($Sections['modules'] ?? [] as $Class => $Enabled) {
            if (!is_string($Class) || !is_array($Enabled)) { throw new \InvalidArgumentException('Modules require class/environment maps.'); }
            foreach ($Enabled as $Environment => $Value) {
                if (!is_string($Environment) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Environment) !== 1 || !is_bool($Value)) {
                    throw new \InvalidArgumentException('Invalid module activation.');
                }
            }
        }
        foreach ($Sections['services'] ?? [] as $Id => $Definition) {
            if (!is_string($Id) || $Id === '' || !is_array($Definition)
                || array_diff(array_keys($Definition), ['class', 'factory', 'arguments', 'shared'])
                || (isset($Definition['class']) === isset($Definition['factory']))) {
                throw new \InvalidArgumentException('Services require exactly one class or factory.');
            }
            if (isset($Definition['class']) && (!is_string($Definition['class']) || $Definition['class'] === '')) {
                throw new \InvalidArgumentException('Service class must be a non-empty string.');
            }
            if (isset($Definition['factory']) && (!is_array($Definition['factory']) || !array_is_list($Definition['factory'])
                || count($Definition['factory']) !== 2 || !is_string($Definition['factory'][0]) || !is_string($Definition['factory'][1]))) {
                throw new \InvalidArgumentException('Service factory requires [class or @service, method].');
            }
            if (!is_array($Definition['arguments'] ?? []) || !array_is_list($Definition['arguments'] ?? [])
                || !is_bool($Definition['shared'] ?? true)) {
                throw new \InvalidArgumentException('Service arguments must be a list and shared a boolean.');
            }
        }
        $Commands = $Sections['commands'] ?? [];
        if (!array_is_list($Commands) || count(array_unique($Commands, SORT_REGULAR)) !== count($Commands)) {
            throw new \InvalidArgumentException('Commands require a unique list of service identifiers.');
        }
        foreach ($Commands as $Id) { if (!is_string($Id) || $Id === '') { throw new \InvalidArgumentException('Invalid command service.'); } }
        foreach ($Sections['routes'] ?? [] as $Name => $Route) {
            if (!is_string($Name) || $Name === '' || !is_array($Route)
                || (array_key_exists('enabled', $Route) && !is_bool($Route['enabled']))) {
                throw new \InvalidArgumentException('Routes require a name and a boolean enabled flag when supplied.');
            }
            // An activation-only entry refers to an existing named attribute route.
            if (array_keys($Route) === ['enabled']) { continue; }
            if (array_diff(array_keys($Route), ['path', 'methods', 'controller', 'enabled'])
                || !is_string($Route['path'] ?? null) || !str_starts_with($Route['path'], '/')
                || !is_array($Route['controller'] ?? null) || !array_is_list($Route['controller']) || count($Route['controller']) !== 2
                || !is_string($Route['controller'][0]) || !is_string($Route['controller'][1])) {
                throw new \InvalidArgumentException('Route requires a path and [service, method].');
            }
            $Methods = $Route['methods'] ?? ['GET'];
            if (!is_array($Methods) || !array_is_list($Methods) || $Methods === []) { throw new \InvalidArgumentException('Route methods require a list.'); }
            foreach ($Methods as $Method) {
                if (!is_string($Method) || preg_match('/\A[A-Z]+\z/', $Method) !== 1) { throw new \InvalidArgumentException('Invalid HTTP method.'); }
            }
        }
    }

    public static function Resolve(array $Document, string $Environment): array
    {
        self::Validate($Document);
        $Override = $Document['environments'][$Environment] ?? [];
        $Resolved = $Document;
        unset($Resolved['environments']);
        foreach ($Override as $Section => $Values) {
            $Resolved[$Section] = match ($Section) {
                'parameters' => self::Merge($Resolved[$Section], $Values),
                'commands' => $Values,
                'routes' => self::MergeRoutes($Resolved[$Section], $Values),
                default => array_replace($Resolved[$Section], $Values),
            };
        }
        return $Resolved;
    }

    private static function Merge(array $Base, array $Override): array
    {
        foreach ($Override as $Key => $Value) {
            $Base[$Key] = isset($Base[$Key]) && is_array($Base[$Key]) && is_array($Value)
                && !array_is_list($Base[$Key]) && !array_is_list($Value) ? self::Merge($Base[$Key], $Value) : $Value;
        }
        return $Base;
    }

    private static function MergeRoutes(array $Base, array $Override): array
    {
        foreach ($Override as $Name => $Route) {
            $Base[$Name] = array_keys($Route) === ['enabled'] && isset($Base[$Name])
                ? array_replace($Base[$Name], $Route) : $Route;
        }
        return $Base;
    }

    public static function InitialValues(mixed $Value, Bootstrap $Bootstrap): mixed
    {
        if ($Value === '%bootstrap.connection%') {
            $Parameters = $Bootstrap->ConnectionParameters();
            if ($Parameters === []) { throw new \InvalidArgumentException('This initial template needs SQL bootstrap coordinates or explicit database parameters.'); }
            return $Parameters;
        }
        if (is_array($Value)) { return array_map(static fn ($Item) => self::InitialValues($Item, $Bootstrap), $Value); }
        return $Value;
    }
}
