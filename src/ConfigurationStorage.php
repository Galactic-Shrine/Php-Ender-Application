<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Storage\VersionedStoreInterface;

final readonly class ConfigurationStorage
{
    public function __construct(public VersionedStoreInterface $Store, private ?\Closure $Closer = null) {}
    public function Initialize(): void
    {
        if (method_exists($this->Store, 'InitializeSchema')) { $this->Store->InitializeSchema(); }
    }
    public function Close(): void { ($this->Closer ?? static fn () => null)(); }
}