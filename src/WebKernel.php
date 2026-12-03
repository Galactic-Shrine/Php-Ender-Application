<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\Event\KernelExceptionEvent;
use GalacticShrine\Ender\Runtime\Runtime;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\WebAppBundle\WebAppFactory;
use GalacticShrine\Ender\WebAppBundle\WebApplication;

/** Optional web facade: the consuming application explicitly requires ender/webapp. */
class WebKernel extends Kernel
{
    private ?Request $Request = null;
    private WebApplication $Web;

    protected function CreateRuntime(Configuration $Configuration): Runtime
    {
        $Locale = $Configuration->Get('framework.locale', 'fr');
        $Requested = $this->Request?->QueryParameter('lang');
        if (is_string($Requested) && in_array($Requested, $Configuration->Get('framework.locales', ['fr', 'en']), true)) {
            $Locale = $Requested;
        }
        $this->Web = WebAppFactory::Create($this->ProjectDirectory, $this->ProjectDirectory . '/templates',
            LoadDotEnv: false, Locale: $Locale,
            CacheDirectory: $Configuration->Get('odyssey.cache', false)
                ? $this->ProjectDirectory . '/var/cache/' . $Configuration->Environment . '/odyssey' : null);
        $Services = $this->Web->Runtime()->Services();
        $Services->Set(WebApplication::class, $this->Web);
        $Translator = $Services->Get(TextManager::class);
        $Translator->setDefaultLanguage($Locale);
        foreach (glob($this->ProjectDirectory . '/translations/*.json') ?: [] as $File) { $Translator->loadFile($File); }
        $Services->Get(EventDispatcher::class)->AddListener(KernelExceptionEvent::class,
            fn (KernelExceptionEvent $Event) => $this->Report($Event->Error));
        return $this->Web->Runtime();
    }

    protected function AfterBoot(): void
    {
        RouteLoader::Load($this->Loader, $this->Configuration, $this->Web->Router(), $this->Runtime->Services());
        foreach ($this->Configuration->Get('framework.middlewares', []) as $Id) {
            $this->Web->Kernel()->AddMiddleware($this->Runtime->Services()->Get($Id));
        }
    }

    public function Handle(Request $Request): Response
    {
        $this->Request = $Request;
        try { $this->Boot(); return $this->Web->Handle($Request); }
        catch (\Throwable $Error) { $this->Report($Error); return new Response('Application startup failed.', 500); }
        finally { $this->Terminate(); $this->Request = null; }
    }
}
