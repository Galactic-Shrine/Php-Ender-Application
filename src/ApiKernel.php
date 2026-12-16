<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\HttpKernel;
use GalacticShrine\Ender\Routing\Router;
use GalacticShrine\Ender\Runtime\Runtime;

/** API application without a template engine dependency. */
class ApiKernel extends Kernel
{
    protected function CreateRuntime(Configuration $Configuration): Runtime
    {
        $Runtime = new Runtime($this->ProjectDirectory);
        $Router = new Router();
        $Events = new \GalacticShrine\Ender\EventDispatcher\EventDispatcher();
        $Locale = $Configuration->Get('framework.locale', 'en');
        $Texts = $this->ExceptionTranslations($Configuration->Get('framework.translation_fallback_locale', 'en'));
        $Runtime->Services()->Set(\GalacticShrine\Ender\TextManager\TextManager::class, $Texts);
        $Runtime->Services()->Set(\GalacticShrine\Ender\EventDispatcher\EventDispatcher::class, $Events);
        $Runtime->Services()->Set(Router::class, $Router);
        $Runtime->Services()->Set(HttpKernel::class, new HttpKernel(
            $Router, ErrorLogger: $this->Report(...), Events: $Events, Translator: $Texts, Locale: $Locale,
            LocaleResolver: fn (Request $Request): string => $this->RequestLocale($Request, $Configuration, 'en'),
        ));
        return $Runtime;
    }

    protected function AfterBoot(): void
    {
        $Services = $this->Runtime->Services();
        RouteLoader::Load($this->Loader, $this->Configuration, $Services->Get(Router::class), $Services, $this->DiscoveredServices);
        foreach ($this->Configuration->Get('framework.middlewares', []) as $Id) {
            $Services->Get(HttpKernel::class)->AddMiddleware($Services->Get($Id));
        }
    }

    public function Handle(Request $Request): Response
    {
        try {
            $Request = $this->BootForRequest($Request);
            if ($Request instanceof Response) { return $Request; }
            return $this->Runtime->Services()->Get(HttpKernel::class)->Handle($Request);
        } catch (\Throwable $Error) { $this->Report($Error); return new Response('Application startup failed.', 500); }
        finally { $this->Terminate(); }
    }
}
