<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Console\Application;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\DotEnv\DotEnv;
use GalacticShrine\Ender\Runtime\Runtime;

/** Shared application lifecycle for CLI, API and web applications. */
class Kernel
{
    protected ?Runtime $Runtime = null;
    protected Configuration $Configuration;
    protected ConfigurationLoader $Loader;

    public function __construct(protected readonly string $ProjectDirectory)
    {
        if (!is_dir($ProjectDirectory)) { throw new \InvalidArgumentException('Application directory does not exist.'); }
    }

    public function Boot(): void
    {
        if ($this->Runtime !== null) { return; }
        (new DotEnv())->BootEnv($this->ProjectDirectory);
        $Environment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'dev';
        $this->Loader = new ConfigurationLoader($this->ProjectDirectory, $Environment);
        $this->Configuration = $this->Loader->Packages();
        try {
            $this->Runtime = $this->CreateRuntime($this->Configuration);
            $this->Runtime->Boot(false);
            $Services = $this->Runtime->Services();
            $Services->Set(Configuration::class, $this->Configuration);
            $Console = new Application($this->Report(...));
            $Console->Add(new AboutCommand($this->Configuration));
            $Console->Add(new AssetInstallCommand($this->ProjectDirectory));
            $Services->Set(Application::class, $Console);
            $BundleFile = $this->ProjectDirectory . '/config/bundles.php';
            $Bundles = is_file($BundleFile) ? $this->Loader->Read($BundleFile) : [];
            if (!is_array($Bundles)) { throw new \UnexpectedValueException('bundles.php must return a module map.'); }
            foreach ($Bundles as $Class => $Environments) {
                if (!is_array($Environments)) { throw new \UnexpectedValueException('Module environments must be a map.'); }
                if (($Environments[$Environment] ?? $Environments['all'] ?? false) !== true) { continue; }
                $Module = new $Class();
                if (!$Module instanceof ModuleInterface) { throw new \UnexpectedValueException('Application modules must implement ModuleInterface.'); }
                $Module->Register($Services, $this->Configuration);
            }
            foreach (['services', 'services_' . $Environment] as $Name) {
                $File = $this->Loader->Select($this->ProjectDirectory . '/config/' . $Name);
                if ($File !== null) { $this->LoadServices($this->Loader->Read($File), $Services); }
            }
            $this->AfterBoot();
        } catch (\Throwable $Error) {
            $this->Terminate();
            throw $Error;
        }
    }

    protected function CreateRuntime(Configuration $Configuration): Runtime { return new Runtime($this->ProjectDirectory); }
    protected function AfterBoot(): void {}

    private function LoadServices(mixed $Definitions, Container $Services): void
    {
        if ($Definitions instanceof \Closure) { $Definitions($Services, $this->Configuration); return; }
        if (!is_array($Definitions)) { throw new \UnexpectedValueException('Services require a PHP closure or a declarative map.'); }
        foreach ($Definitions as $Id => $Definition) {
            if (!is_array($Definition) || !is_string($Definition['class'] ?? null)) {
                throw new \UnexpectedValueException('Declarative services require a class and optional arguments.');
            }
            $Class = $Definition['class'];
            $Arguments = $Definition['arguments'] ?? [];
            if (!is_array($Arguments) || !array_is_list($Arguments)) { throw new \UnexpectedValueException('Service arguments must be a list.'); }
            $Configuration = $this->Configuration;
            $Services->Factory($Id, static fn (Container $Container): object => new $Class(...array_map(
                static fn (mixed $Value): mixed => is_string($Value) && str_starts_with($Value, '@')
                    ? $Container->Get(substr($Value, 1)) : $Configuration->Resolve($Value), $Arguments)));
        }
    }

    public function Services(): Container { $this->Boot(); return $this->Runtime->Services(); }

    public function Console(array $Arguments, OutputInterface $Output): int
    {
        try {
            $this->Boot();
            return $this->Runtime->Services()->Get(Application::class)->Run($Arguments, $Output);
        } catch (\Throwable $Error) {
            $this->Report($Error);
            $Output->Writeln('Application startup failed. See var/log/application.log.', true);
            return 1;
        } finally { $this->Terminate(); }
    }

    public function Terminate(): void
    {
        $Runtime = $this->Runtime;
        $this->Runtime = null;
        $Runtime?->Terminate();
    }

    public function Report(\Throwable $Error): void
    {
        $Directory = $this->ProjectDirectory . '/var/log';
        if (!is_dir($Directory)) { @mkdir($Directory, 0700, true); }
        // Exception messages remain private, never sent in HTTP responses.
        error_log(date('c') . ' ' . $Error . "\n", 3, $Directory . '/application.log');
    }
}
