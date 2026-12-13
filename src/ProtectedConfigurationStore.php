<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Storage\{VersionedStoreInterface, RevisionAwareStoreInterface};

/** Applies the bootstrap boundary to imports, recipes and every native config writer. */
final readonly class ProtectedConfigurationStore implements RevisionAwareStoreInterface
{
    public function __construct(private VersionedStoreInterface $Store, private DatabaseProfile $Profile) {}
    public function InitializeSchema(): void { if (method_exists($this->Store, 'InitializeSchema')) { $this->Store->InitializeSchema(); } }
    public function SchemaPlan(): array
    {
        if (!$this->Store instanceof SqlConfigurationStore) {
            throw ExceptionMessages::Attach(
                new \LogicException('Migration requires configuration tables.'),
                'ender.config.migration_target_incompatible',
            );
        }
        return $this->Store->SchemaPlan();
    }
    public function Load(string $Key): array
    {
        $Snapshot = $this->Store->Load($Key);
        if ($Snapshot['revision'] > 0) { $this->Profile->Validate($Snapshot['data']); }
        return $Snapshot;
    }
    public function Revision(string $Key): int
    {
        return $this->Store instanceof RevisionAwareStoreInterface ? $this->Store->Revision($Key) : $this->Store->Load($Key)['revision'];
    }
    public function Save(string $Key, int $ExpectedRevision, array $Data): int
    {
        $this->Profile->Validate($Data);
        return $this->Store->Save($Key, $ExpectedRevision, $Data);
    }
    public function ImportSnapshot(string $Key, int $Revision, array $Data): int
    {
        $this->Profile->Validate($Data);
        if (!$this->Store instanceof SqlConfigurationStore) {
            throw ExceptionMessages::Attach(
                new \LogicException('Migration requires configuration tables.'),
                'ender.config.migration_target_incompatible',
            );
        }
        return $this->Store->ImportSnapshot($Key, $Revision, $Data);
    }
}
