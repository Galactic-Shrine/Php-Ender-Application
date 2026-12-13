<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;

/** Code-owned column declarations. Configuration imports never define SQL identifiers/types. */
final readonly class ConfigurationSchema
{
    public array $Packages;

    public function __construct(array $Packages = [])
    {
        $BuiltIn = [
            'framework' => ['name' => 'string', 'locale' => 'string', 'locales' => 'json', 'middlewares' => 'json', 'controllers' => 'json'],
            'odyssey' => ['cache' => 'bool'],
            'devtool' => ['enabled' => 'bool', 'toolbar' => 'bool', 'path' => 'string', 'max_profiles' => 'int', 'lifetime' => 'int'],
            'doctrine' => ['label' => 'string', 'entity_paths' => 'json', 'migrations' => 'json', 'middlewares' => 'json'],
        ];
        foreach ($Packages as $Name => $Fields) {
            if (isset($BuiltIn[$Name])) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Cannot replace a built-in configuration package.'),
                    'ender.config.schema_package_conflict',
                );
            }
            $BuiltIn[$Name] = $Fields;
        }
        foreach ($BuiltIn as $Name => $Fields) {
            self::Identifier($Name);
            if (in_array($Name, ['routing', 'services', 'modules', 'commands', 'recipes'], true) || !is_array($Fields) || $Fields === []) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Invalid package declaration.'),
                    'ender.config.schema_package_invalid',
                );
            }
            foreach ($Fields as $Field => $Type) {
                self::Identifier($Field);
                if (!is_string($Type) || !in_array(ltrim($Type, '?'), ['string', 'bool', 'int', 'float', 'json'], true)) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Invalid configuration column type.'),
                        'ender.config.schema_type_invalid',
                    );
                }
            }
        }
        $this->Packages = $BuiltIn;
    }

    private static function Identifier(mixed $Name): void
    {
        if (!is_string($Name) || preg_match('/\A[a-z][a-z0-9_]{0,47}\z/D', $Name) !== 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Configuration identifiers require lower-case letters, digits and underscores.'),
                'ender.config.schema_identifier_invalid',
            );
        }
    }

    public function Tables(): array
    {
        $Tables = [];
        foreach ($this->Packages as $Name => $Fields) { $Tables['package_' . $Name] = $Fields; }
        return $Tables + [
            'package_routing' => ['path' => 'string', 'methods' => 'json', 'controller' => 'json', 'enabled' => 'bool'],
            'package_services' => ['class' => '?string', 'factory' => '?json', 'arguments' => '?json', 'shared' => '?bool'],
            'package_modules' => ['enabled' => 'json'],
            'package_commands' => ['service' => 'string'],
            'package_recipes' => ['definition' => 'json_value'],
        ];
    }

    public function Fingerprint(): string { return hash('sha256', json_encode($this->Tables(), JSON_THROW_ON_ERROR)); }

    public function Validate(array $Document): void
    {
        ConfigurationDocument::Validate($Document);
        foreach ([$Document, ...array_values($Document['environments'] ?? [])] as $Scope) {
            foreach ($Scope['parameters'] ?? [] as $Name => $Values) {
                if (!isset($this->Packages[$Name]) || !is_array($Values)) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Undeclared configuration package: ' . $Name),
                        'ender.config.schema_package_unknown',
                    );
                }
                foreach ($Values as $Field => $Value) {
                    $Type = $this->Packages[$Name][$Field] ?? null;
                    if ($Type === null) {
                        throw ExceptionMessages::Attach(
                            new \InvalidArgumentException('Undeclared configuration field: ' . $Name . '.' . $Field),
                            'ender.config.schema_field_unknown',
                        );
                    }
                    self::ValidateValue($Value, $Type);
                }
            }
        }
    }

    public static function ValidateValue(mixed $Value, string $Type): void
    {
        if ($Value === null && str_starts_with($Type, '?')) { return; }
        $Valid = match (ltrim($Type, '?')) {
            'string' => is_string($Value), 'bool' => is_bool($Value), 'int' => is_int($Value),
            'float' => is_float($Value) && is_finite($Value), 'json' => is_array($Value), default => false,
        };
        if (!$Valid) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Configuration value does not match its declared column type.'),
                'ender.config.schema_value_invalid',
            );
        }
    }
}
