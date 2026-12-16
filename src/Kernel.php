<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Console\Application;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\ExceptionBundle\ExceptionCatalog;
use GalacticShrine\Ender\HttpFoundation\Request;
use GalacticShrine\Ender\HttpFoundation\Response;
use GalacticShrine\Ender\Runtime\Runtime;
use GalacticShrine\Ender\TextManager\TextManager;

/** Shared lifecycle: all application definitions come from one selected persisted store. */
class Kernel
{
    protected ?Runtime $Runtime = null;
    protected Configuration $Configuration;
    protected ConfigurationLoader $Loader;
    protected ?SiteRouting $SiteRouting = null;
    private ?Bootstrap $PreparedBootstrap = null;
    /** @var array<class-string, \ReflectionClass> */
    protected array $DiscoveredServices = [];

    public function __construct(protected readonly string $ProjectDirectory)
    {
        if (!is_dir($ProjectDirectory)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Application directory does not exist.'),
                'ender.config.application_directory_unavailable',
            );
        }
    }

    private function LoadConfiguration(?Request $Request = null): Bootstrap
    {
        $Bootstrap = Bootstrap::FromDirectory($this->ProjectDirectory);
        $this->Loader = new ConfigurationLoader($this->ProjectDirectory, $Bootstrap->Environment, $Bootstrap->Cache(), $Bootstrap->Database);
        $Storage = $Bootstrap->Open();
        try { $this->Configuration = $this->Loader->Load($Storage->Store, $Bootstrap->Key); }
        finally { $Storage->Close(); }
        $this->SiteRouting = SiteRouting::Select($this->Configuration, $Request);
        return $Bootstrap;
    }

    /**
     * [EN] Select the site from the same configuration snapshot used by Boot, before any module or template.
     * [FR] Sélectionne le site dans l'instantané utilisé par Boot, avant les modules et les vues.
     */
    protected function BootForRequest(Request $Request): Request|Response {
        if ($this->Runtime !== null && $this->SiteRouting !== null) {
            // A prior Services() or Boot() call had no HTTP authority.
            $this->Terminate();
        }
        if ($this->Runtime === null) {
            $this->PreparedBootstrap = $this->LoadConfiguration($Request);
            if ($this->SiteRouting !== null) {
                if ($this->SiteRouting->Site === null) {
                    return new Response('', 400, ['cache-control' => 'no-store']);
                }
                $Request = $Request->WithAttribute(SiteRouting::ATTRIBUTE, $this->SiteRouting->Site);
            }
        }
        $this->Boot();
        return $Request;
    }

    public function Boot(): void
    {
        if ($this->Runtime !== null) { return; }
        $Bootstrap = $this->PreparedBootstrap ?? $this->LoadConfiguration();
        $this->PreparedBootstrap = null;
        $Definitions = $this->Loader->Definitions();
        try {
            $this->Runtime = $this->CreateRuntime($this->Configuration);
            $this->Runtime->Boot(false);
            $Services = $this->Runtime->Services();
            $Services->Set(Configuration::class, $this->Configuration);
            $Texts = $Services->Has(TextManager::class) ? $Services->Get(TextManager::class) : null;
            $Console = $this->ManagementConsole($this->Configuration, $Texts);
            $Console->Add(new AboutCommand($this->Configuration));
            $Services->Set(Application::class, $Console);
            ServiceLoader::Load($Definitions['services'], $Services, $this->Configuration);
            if ($this->SiteRouting !== null) {
                $Services->Set(SiteRouting::class, $this->SiteRouting);
            }
            if ($Bootstrap->Database !== null) {
                $Services->Factory(\Doctrine\DBAL\Connection::class, function () use ($Bootstrap): \Doctrine\DBAL\Connection {
                    $Connection = $this->CreateDatabaseConnection($Bootstrap->Database, $this->Configuration);
                    $this->Runtime->OnTerminate(static fn () => $Connection->close());
                    return $Connection;
                });
            }
            $this->RegisterModules($Definitions['modules'], $Services);
            $this->DiscoveredServices = ServiceDiscovery::Register($this->ProjectDirectory, $this->DiscoveryPaths(), $Services);
            foreach ($Definitions['commands'] as $Id) { $Console->Add($Services->Get($Id)); }
            $this->AfterBoot();
        } catch (\Throwable $Error) {
            $this->Terminate();
            throw $Error;
        }
    }

    private function RegisterModules(array $Modules, Container $Services): void
    {
        $Environment = $this->Configuration->Environment;
        foreach ($Modules as $Class => $Environments) {
            if (($Environments[$Environment] ?? $Environments['all'] ?? false) !== true) { continue; }
            $Module = is_subclass_of($Class, ModuleInterface::class) ? new \ReflectionClass($Class) : null;
            if ($Module === null || !$Module->isInstantiable() || ($Module->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
                throw ExceptionMessages::Attach(
                    new \UnexpectedValueException("Invalid application module '$Class': expected an installed, instantiable "
                        . 'ModuleInterface implementation with no required constructor arguments.'),
                    'ender.config.module_incompatible',
                );
            }
            $Module->newInstance()->Register($Services, $this->Configuration);
        }
    }

    protected function CreateRuntime(Configuration $Configuration): Runtime { return new Runtime($this->ProjectDirectory); }
    /** Code-owned customization for DBAL types/middlewares; coordinates remain in the protected profile. */
    protected function CreateDatabaseConnection(DatabaseProfile $Database, Configuration $Configuration): \Doctrine\DBAL\Connection { return $Database->Connect(); }
    protected function AfterBoot(): void {}
    /** @return array<string, string> Namespace prefixes mapped to project-relative directories. */
    protected function DiscoveryPaths(): array { return []; }
    public function Services(): Container { $this->Boot(); return $this->Runtime->Services(); }

    protected function ExceptionTranslations(string $Default = 'en'): TextManager
    {
        $Texts = new TextManager($Default);
        ExceptionCatalog::populate($Texts);
        return $Texts;
    }

    protected function RequestLocale(Request $Request, Configuration $Configuration, string $Default): string
    {
        $Requested = $Request->QueryParameter('lang');
        $Requested = is_string($Requested) ? TextManager::normalizeLanguage($Requested) : null;
        if ($Requested !== null) {
            foreach ($Configuration->Get('framework.locales', ['fr', 'en']) as $Locale) {
                if (is_string($Locale) && TextManager::normalizeLanguage($Locale) === $Requested) {
                    return $Requested;
                }
            }
        }
        $Locale = $Configuration->Get('framework.locale', $Default);
        return TextManager::normalizeLanguage($Locale) ?? $Locale;
    }

    private function ManagementConsole(?Configuration $Configuration = null, ?TextManager $Texts = null): Application
    {
        $Locale = $Configuration?->Get('framework.locale', 'en') ?? 'en';
        $Fallback = $Configuration?->Get('framework.translation_fallback_locale', 'en') ?? 'en';
        $Console = new Application($this->Report(...), $Texts ?? $this->ExceptionTranslations($Fallback), $Locale);
        $Console->Add(new ConfigurationMigrationCommand($this->ProjectDirectory));
        foreach (['init', 'status', 'export', 'import'] as $Operation) {
            $Console->Add(new ConfigurationCommand($this->ProjectDirectory, $Operation));
        }
        if (class_exists(\GalacticShrine\Ender\Asset\AssetPublisher::class)) {
            $Console->Add(new AssetInstallCommand($this->ProjectDirectory));
            foreach (['publish', 'restore', 'prune'] as $Operation) {
                $Console->Add(new AssetCommand($this->ProjectDirectory, $Operation));
            }
        }
        if (class_exists(\GalacticShrine\Ender\Recipes\RecipeCommand::class)) {
            foreach (['list', 'plan', 'apply', 'update', 'remove', 'status', 'reconcile'] as $Operation) {
                $Console->Add(new \GalacticShrine\Ender\Recipes\RecipeCommand($this->ProjectDirectory, $Operation));
            }
        }
        return $Console;
    }

    public function Console(array $Arguments, OutputInterface $Output): int
    {
        try {
            $Name = $Arguments[0] ?? '';
            $Requested = $Name === 'help' ? ($Arguments[1] ?? '') : $Name;
            if (str_starts_with($Requested, 'config:') || str_starts_with($Requested, 'recipes:')
                || (str_starts_with($Requested, 'assets:') && in_array(substr($Requested, 7), AssetCommand::OPERATIONS, true))) {
                return $this->ManagementConsole()->Run($Arguments, $Output);
            }
            $this->Boot();
            return $this->Runtime->Services()->Get(Application::class)->Run($Arguments, $Output);
        } catch (\Throwable $Error) {
            $this->Report($Error);
            $Output->Writeln('Application startup failed. See var/log/application.log. Initialize configuration with config:init if needed.', true);
            return 1;
        } finally { $this->Terminate(); }
    }

    public function Terminate(): void
    {
        $Runtime = $this->Runtime;
        $this->Runtime = null;
        $this->SiteRouting = null;
        $this->PreparedBootstrap = null;
        $this->DiscoveredServices = [];
        $Runtime?->Terminate();
    }

    public function Report(\Throwable $Error): void
    {
        $Directory = $this->ProjectDirectory . '/var/log';
        if (!is_dir($Directory)) { @mkdir($Directory, 0700, true); }
        $Environment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');
        $Diagnostic = $Environment === 'prod'
            ? sprintf('%s at %s:%d', $Error::class, basename($Error->getFile()), $Error->getLine())
            : (string) $Error;
        error_log(date('c') . ' ' . $Diagnostic . "\n", 3, $Directory . '/application.log');
    }
}
