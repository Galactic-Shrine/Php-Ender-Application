<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Console\Application;
use GalacticShrine\Ender\Console\Output\OutputInterface;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Ender\Runtime\Runtime;

/** Shared lifecycle: all application definitions come from one selected persisted store. */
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
        $Bootstrap = Bootstrap::FromDirectory($this->ProjectDirectory);
        $this->Loader = new ConfigurationLoader($this->ProjectDirectory, $Bootstrap->Environment, $Bootstrap->Cache());
        $Storage = $Bootstrap->Open();
        try { $this->Configuration = $this->Loader->Load($Storage->Store, $Bootstrap->Key); }
        finally { $Storage->Close(); }
        $Definitions = $this->Loader->Definitions();
        try {
            $this->Runtime = $this->CreateRuntime($this->Configuration);
            $this->Runtime->Boot(false);
            $Services = $this->Runtime->Services();
            $Services->Set(Configuration::class, $this->Configuration);
            $Console = $this->ManagementConsole();
            $Console->Add(new AboutCommand($this->Configuration));
            $Console->Add(new AssetInstallCommand($this->ProjectDirectory));
            $Services->Set(Application::class, $Console);
            ServiceLoader::Load($Definitions['services'], $Services, $this->Configuration);
            foreach ($Definitions['modules'] as $Class => $Environments) {
                if (($Environments[$Bootstrap->Environment] ?? $Environments['all'] ?? false) !== true) { continue; }
                $Module = new $Class();
                if (!$Module instanceof ModuleInterface) { throw new \UnexpectedValueException('Application modules must implement ModuleInterface.'); }
                $Module->Register($Services, $this->Configuration);
            }
            foreach ($Definitions['commands'] as $Id) { $Console->Add($Services->Get($Id)); }
            $this->AfterBoot();
        } catch (\Throwable $Error) {
            $this->Terminate();
            throw $Error;
        }
    }

    protected function CreateRuntime(Configuration $Configuration): Runtime { return new Runtime($this->ProjectDirectory); }
    protected function AfterBoot(): void {}
    public function Services(): Container { $this->Boot(); return $this->Runtime->Services(); }

    private function ManagementConsole(): Application
    {
        $Console = new Application($this->Report(...));
        foreach (['init', 'status', 'export', 'import'] as $Operation) {
            $Console->Add(new ConfigurationCommand($this->ProjectDirectory, $Operation));
        }
        if (class_exists(\GalacticShrine\Ender\Recipes\RecipeCommand::class)) {
            foreach (['list', 'plan', 'apply', 'remove'] as $Operation) {
                $Console->Add(new \GalacticShrine\Ender\Recipes\RecipeCommand($this->ProjectDirectory, $Operation));
            }
        }
        return $Console;
    }

    public function Console(array $Arguments, OutputInterface $Output): int
    {
        try {
            $Name = $Arguments[0] ?? '';
            if (str_starts_with($Name, 'config:') || str_starts_with($Name, 'recipes:') || ($Name === 'help' && (str_starts_with($Arguments[1] ?? '', 'config:') || str_starts_with($Arguments[1] ?? '', 'recipes:')))) {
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
        $Runtime?->Terminate();
    }

    public function Report(\Throwable $Error): void
    {
        $Directory = $this->ProjectDirectory . '/var/log';
        if (!is_dir($Directory)) { @mkdir($Directory, 0700, true); }
        error_log(date('c') . ' ' . $Error . "\n", 3, $Directory . '/application.log');
    }
}
