<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Storage\VersionedStoreInterface;
use GalacticShrine\Ender\Storage\RevisionAwareStoreInterface;

/** Reads one persisted snapshot. Never executes config PHP or falls back to seed files. */
final class ConfigurationLoader
{
    private array $Definitions = [];
    public function __construct(private readonly string $Root, private readonly string $Environment,
        private readonly ?ConfigurationCache $Cache = null, private readonly ?DatabaseProfile $Database = null)
    {
        if (!is_dir($Root) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Environment) !== 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid project directory or environment.'),
                'ender.config.application_location_invalid',
            );
        }
    }
    public function Load(VersionedStoreInterface $Store, string $Key): Configuration
    {
        $CanCache = $this->Cache !== null && $Store instanceof RevisionAwareStoreInterface;
        if ($CanCache) {
            // Always consult the authority first. An outage must never serve stale configuration.
            $Revision = $Store->Revision($Key);
            if ($Revision === 0) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Application configuration is missing. Run config:init explicitly.'),
                    'ender.config.initialization_required',
                );
            }
            if (($Definitions = $this->Cache->Read($Revision)) !== null) {
                $this->Definitions = $Definitions;
                $this->Database?->Validate($Definitions);
                return new Configuration($Definitions['parameters'], $this->Root, $this->Environment, $this->Database);
            }
        }
        $Snapshot = $Store->Load($Key);
        $Values = $Snapshot['data'];
        if ($Values === []) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Application configuration is missing. Run config:init explicitly.'),
                'ender.config.initialization_required',
            );
        }
        $this->Definitions = ConfigurationDocument::Resolve($Values, $this->Environment);
        $this->Database?->Validate($this->Definitions);
        if ($CanCache) { $this->Cache->Write($Snapshot['revision'], $this->Definitions); }
        return new Configuration($this->Definitions['parameters'], $this->Root, $this->Environment, $this->Database);
    }
    public function Definitions(): array { return $this->Definitions; }
}
