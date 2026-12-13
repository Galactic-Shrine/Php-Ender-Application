<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Application;

/** Keeps the existing command entry point for source installation. */
final readonly class AssetInstallCommand extends AssetCommand
{
    public function __construct(string $Root)
    {
        parent::__construct($Root, 'install');
    }
}
