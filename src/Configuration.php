<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;

/** Immutable application settings; secrets are resolved only when requested. */
final readonly class Configuration
{
    public function __construct(private array $Values, public string $ProjectDirectory, public string $Environment, private ?DatabaseProfile $Database = null) {}

    public function Get(string $Path, mixed $Default = null): mixed
    {
        $Value = $this->Values;
        if ($this->Database !== null) {
            [$Domain, $Field] = explode('.', $this->Database->Parameter);
            $Value[$Domain][$Field] = $this->Database->Parameters();
        }
        foreach (explode('.', $Path) as $Part) {
            if (!is_array($Value) || !array_key_exists($Part, $Value)) { return $Default; }
            $Value = $Value[$Part];
        }
        return $this->Resolve($Value);
    }

    public function Resolve(mixed $Value): mixed
    {
        if (is_array($Value)) { return array_map($this->Resolve(...), $Value); }
        if (!is_string($Value)) { return $Value; }
        $Value = str_replace(['%project_dir%', '%environment%'], [$this->ProjectDirectory, $this->Environment], $Value);
        return preg_replace_callback('/%env\(([A-Z_][A-Z0-9_]*)\)%/', static function (array $Match): string {
            $Result = $_SERVER[$Match[1]] ?? $_ENV[$Match[1]] ?? getenv($Match[1]);
            if (!is_string($Result)) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Missing environment variable: ' . $Match[1]),
                    'ender.config.environment_value_missing',
                );
            }
            return $Result;
        }, $Value);
    }
}
