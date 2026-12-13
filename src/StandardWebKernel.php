<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Odyssey\Environment\Environment;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\TextManager\TextManager;

/** Web kernel for projects using the skeleton's App namespace and template layout. */
class StandardWebKernel extends WebKernel
{
    protected function DiscoveryPaths(): array
    {
        return [
            'App\\Service\\' => 'src/Service',
            'App\\Controller\\' => 'src/Controller',
        ];
    }

    protected function RequestLocale(Request $Request, Configuration $Configuration, string $Default): string
    {
        $Locale = $Configuration->Get('framework.locale', $Default);
        return TextManager::normalizeLanguage($Locale) ?? $Locale;
    }

    protected function AfterBoot(): void
    {
        parent::AfterBoot();
        $Services = $this->Runtime->Services();
        if (!$Services->Has(LocaleSelectorModule::SERVICE)) {
            $Services->Get(Environment::class)->RegisterFilter('language_selector', static fn (mixed $Locale): string => '');
        }
    }
}
