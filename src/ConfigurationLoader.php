<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

/** PHP by default. YAML is optional and data-only; ambiguous filenames are rejected. */
final class ConfigurationLoader
{
    public function __construct(private readonly string $Root, private readonly string $Environment)
    {
        if (!is_dir($Root) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Environment) !== 1) {
            throw new \InvalidArgumentException('Invalid project directory or environment.');
        }
    }

    public function Packages(): Configuration
    {
        $Settings = [];
        foreach ([$this->Root . '/config/packages', $this->Root . '/config/packages/' . $this->Environment] as $Directory) {
            foreach ($this->Files($Directory) as $File) {
                $Values = $this->Read($File);
                if (!is_array($Values)) { throw new \UnexpectedValueException('Package configuration must return an array: ' . $File); }
                $Settings = self::Merge($Settings, $Values);
            }
        }
        return new Configuration($Settings, $this->Root, $this->Environment);
    }

    /** Maps merge recursively; lists are replaced, not merged by numeric index. */
    private static function Merge(array $Base, array $Override): array
    {
        foreach ($Override as $Key => $Value) {
            $Base[$Key] = isset($Base[$Key]) && is_array($Base[$Key]) && is_array($Value)
                && !array_is_list($Value) && !array_is_list($Base[$Key])
                ? self::Merge($Base[$Key], $Value) : $Value;
        }
        return $Base;
    }

    public function Select(string $Base): ?string
    {
        $Files = array_values(array_filter(array_map(static fn (string $Ext): string => $Base . '.' . $Ext,
            ['php', 'yaml', 'yml']), is_file(...)));
        if (count($Files) > 1) { throw new \LogicException('Choose one configuration format for: ' . $Base); }
        return $Files[0] ?? null;
    }

    /** @return list<string> */
    public function Files(string $Directory): array
    {
        $Bases = [];
        foreach (glob($Directory . '/*') ?: [] as $Path) {
            if (is_file($Path) && in_array(pathinfo($Path, PATHINFO_EXTENSION), ['php', 'yaml', 'yml'], true)) {
                $Bases[preg_replace('/\.(php|yaml|yml)$/', '', $Path)] = true;
            }
        }
        ksort($Bases);
        return array_map(fn (string $Base): string => $this->Select($Base), array_keys($Bases));
    }

    public function Read(string $File): mixed
    {
        if (pathinfo($File, PATHINFO_EXTENSION) === 'php') {
            return (static fn (string $Path): mixed => require $Path)($File);
        }
        if (!function_exists('yaml_parse')) { throw new \RuntimeException('YAML configuration requires optional ext-yaml. Use PHP files without it.'); }
        if (filter_var(ini_get('yaml.decode_php'), FILTER_VALIDATE_BOOL)) {
            throw new \RuntimeException('Disable yaml.decode_php before loading application configuration.');
        }
        $Content = file_get_contents($File);
        if ($Content === false || preg_match('/!(?:!php|php\/|<tag:yaml\.org,2002:php)/i', $Content)) {
            throw new \RuntimeException('Unreadable or unsafe YAML configuration.');
        }
        set_error_handler(static function (int $Severity, string $Message): never { throw new \RuntimeException('Invalid YAML configuration.'); });
        try { $Values = yaml_parse($Content, -1, $Documents); }
        finally { restore_error_handler(); }
        if ($Documents !== 1 || !is_array($Values) || !is_array($Values[0] ?? null)) { throw new \RuntimeException('YAML configuration requires one mapping document.'); }
        $Value = $Values[0];
        $this->CheckData($Value);
        return $Value;
    }

    private function CheckData(mixed $Value, int $Depth = 0): void
    {
        if ($Depth > 32) { throw new \RuntimeException('Configuration is nested too deeply.'); }
        if (is_array($Value)) { foreach ($Value as $Item) { $this->CheckData($Item, $Depth + 1); } }
        elseif ($Value !== null && !is_scalar($Value)) { throw new \RuntimeException('YAML configuration accepts data only.'); }
    }
}
