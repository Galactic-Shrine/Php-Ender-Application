<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\EventDispatcher\EventDispatcher;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\HttpKernel\Event\KernelExceptionEvent;
use GalacticShrine\Ender\OdysseyBridge\ThemeContext;
use GalacticShrine\Ender\Runtime\Runtime;
use GalacticShrine\Ender\TextManager\TextManager;
use GalacticShrine\Ender\WebAppBundle\LocaleSelector;
use GalacticShrine\Ender\WebAppBundle\WebAppFactory;
use GalacticShrine\Ender\WebAppBundle\WebApplication;
use GalacticShrine\Odyssey\Environment\Environment;

/** Optional web facade: the consuming application explicitly requires ender/webapp. */
class WebKernel extends Kernel
{
    private WebApplication $Web;

    protected function CreateRuntime(Configuration $Configuration): Runtime
    {
        $Locale = $Configuration->Get('framework.locale', 'fr');
        $TemplatesDirectory = $this->ProjectDirectory . '/templates';
        if (!is_dir($TemplatesDirectory)) {
            $TemplatesDirectory = $this->ProjectDirectory . '/Templates';
        }
        $Options = [
            'LoadDotEnv' => false,
            'Locale' => $Locale,
            'CacheDirectory' => $Configuration->Get('odyssey.cache', false)
                ? $this->ProjectDirectory . '/var/cache/' . $Configuration->Environment . '/odyssey' : null,
            'LocaleResolver' => fn (Request $Request): string => $this->ResolveLocale($Request, $Configuration),
        ];
        $ThemeContext = $this->ResolveThemeContext($Configuration);
        $Site = $this->SiteRouting?->Site;
        if ($Site !== null && $ThemeContext !== null && $ThemeContext->Site !== $Site) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('The Odyssey theme context belongs to a different site.'),
                'ender.config.section_invalid',
            );
        }
        if ($Site !== null && $ThemeContext === null && is_dir($TemplatesDirectory)) {
            $ThemeContext = new ThemeContext($Site, []);
        }
        if ($ThemeContext !== null) {
            $Options['ThemeContext'] = $ThemeContext;
        }
        $this->Web = WebAppFactory::Create($this->ProjectDirectory, $TemplatesDirectory, ...$Options);
        $Services = $this->Web->Runtime()->Services();
        $Services->Set(WebApplication::class, $this->Web);
        $Translator = $Services->Get(TextManager::class);
        $Translator->setDefaultLanguage($Configuration->Get('framework.translation_fallback_locale', 'en'));
        $Directories = $Configuration->Get('framework.translation_directories', ['Translate', 'translations']);
        if (!is_array($Directories) || !array_is_list($Directories)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('framework.translation_directories must be a list of directory paths.'),
                'ender.config.translation_locations_invalid',
            );
        }
        foreach ($Directories as $Directory) {
            if (!is_string($Directory) || trim($Directory) === '') {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Each translation directory must be a nonempty path.'),
                    'ender.config.translation_locations_invalid',
                );
            }
            if (!preg_match('~\A(?:[a-zA-Z]:[\\\\/]|[\\\\/])~', $Directory)) {
                $Directory = $this->ProjectDirectory . '/' . $Directory;
            }
            $Aliases = basename(rtrim(str_replace('\\', '/', $Directory), '/')) === 'Translate'
                ? [
                    'message' => TextManager::DEFAULT_DOMAIN,
                    'Message' => TextManager::DEFAULT_DOMAIN,
                    'exception' => ExceptionMessages::DOMAIN,
                    'Exception' => ExceptionMessages::DOMAIN,
                    'Console' => 'console',
                    'LocaleName' => 'locale-name',
                    'News' => 'news',
                ]
                : [];
            $Translator->loadDirectory($Directory, required: false, domainAliases: $Aliases);
        }
        $Services->Get(EventDispatcher::class)->AddListener(KernelExceptionEvent::class,
            fn (KernelExceptionEvent $Event) => $this->Report($Event->Error));
        if ($Configuration->Environment === 'prod' && $Configuration->Get('odyssey.public_error_pages', true) === true
            && method_exists($this->Web, 'EnablePublicErrorPages')) {
            $this->Web->EnablePublicErrorPages();
        }
        return $this->Web->Runtime();
    }

    protected function ResolveThemeContext(Configuration $Configuration): ?ThemeContext
    {
        return null;
    }

    protected function ResolveLocale(Request $Request, Configuration $Configuration): string
    {
        if ($this->Web->Runtime()->Services()->Has(LocaleSelectorModule::SERVICE)) {
            $Locale = $Configuration->Get('framework.locale', 'fr');
            return $Request->Attribute(LocaleSelector::ATTRIBUTE, TextManager::normalizeLanguage($Locale) ?? $Locale);
        }
        return $this->RequestLocale($Request, $Configuration, 'fr');
    }

    protected function AfterBoot(): void
    {
        RouteLoader::Load($this->Loader, $this->Configuration, $this->Web->Router(), $this->Runtime->Services(), $this->DiscoveredServices);
        foreach ($this->Configuration->Get('framework.middlewares', []) as $Id) {
            $this->Web->Kernel()->AddMiddleware($this->Runtime->Services()->Get($Id));
        }
    }

    public function Handle(Request $Request): Response
    {
        try {
            $Request = $this->BootForRequest($Request);
            if ($Request instanceof Response) { return $Request; }
            $Services = $this->Runtime->Services();
            if ($Services->Has(LocaleSelectorModule::SERVICE)) {
                return $Services->Get(LocaleSelectorModule::SERVICE)->Handle(
                    $Request, $Services->Get(Environment::class), $this->Web->Handle(...),
                );
            }
            return $this->Web->Handle($Request);
        }
        catch (\Throwable $Error) { $this->Report($Error); return new Response('Application startup failed.', 500); }
        finally { $this->Terminate(); }
    }
}
