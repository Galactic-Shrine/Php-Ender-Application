<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\DependencyInjection\Container;

/** Application integration module selected in the persisted configuration document. */
interface ModuleInterface
{
    public function Register(Container $Services, Configuration $Configuration): void;
}
