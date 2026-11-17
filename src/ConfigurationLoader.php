<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Storage\VersionedStoreInterface;
use GalacticShrine\Ender\StorageConfigBridge\VersionedConfigStore;

/** Reads one persisted snapshot. Never executes config PHP or falls back to seed files. */
final class ConfigurationLoader
{
    private array $Definitions = [];
    public function __construct(private readonly string $Root, private readonly string $Environment)
    {
        if (!is_dir($Root) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Environment) !== 1) {
            throw new \InvalidArgumentException('Invalid project directory or environment.');
        }
    }
    public function Load(VersionedStoreInterface $Store, string $Key): Configuration
    {
        $Values = (new VersionedConfigStore($Store, $Key))->read();
        if ($Values === []) { throw new \RuntimeException('Application configuration is missing. Run config:init explicitly.'); }
        $this->Definitions = ConfigurationDocument::Resolve($Values, $this->Environment);
        return new Configuration($this->Definitions['parameters'], $this->Root, $this->Environment);
    }
    public function Definitions(): array { return $this->Definitions; }
}