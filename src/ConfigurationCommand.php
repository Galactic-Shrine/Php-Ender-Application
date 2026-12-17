<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Input\Input;
use GalacticShrine\Ender\Console\Output\OutputInterface;

final readonly class ConfigurationCommand implements CommandInterface
{
    public function __construct(private string $Root, private string $Operation) {}
    public function GetName(): string { return 'config:' . $this->Operation; }
    public function GetDescription(): string
    {
        return match ($this->Operation) {
            'init' => 'Initialize the selected configuration store from --execute and an optional --file=JSON (never overwrite).',
            'import' => 'Replace a configuration snapshot using --file=JSON --expected-revision=N --execute.',
            'export' => 'Export the stored configuration to a new private --file=JSON (may contain credentials).',
            default => 'Show the selected configuration backend, key and revision without values.',
        };
    }
    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        $Input = Input::Parse($Arguments);
        $Allowed = match ($this->Operation) {
            'init' => ['file', 'execute'], 'import' => ['file', 'execute', 'expected-revision'],
            'export' => ['file'], default => [],
        };
        if ($Input->Arguments !== [] || array_diff(array_keys($Input->Options), $Allowed)) {
            $Output->Writeln($this->GetDescription(), true); return 2;
        }
        $Write = in_array($this->Operation, ['init', 'import'], true);
        $File = $Input->Option('file');
        $UseDefault = $this->Operation === 'init' && !$Input->HasOption('file');
        if (($this->Operation !== 'status' && !$UseDefault && (!is_string($File) || $File === ''))
            || ($Write && $Input->Option('execute') !== true)) {
            $Output->Writeln($this->GetDescription(), true); return 2;
        }
        $Expected = $this->Operation === 'init' ? 0 : filter_var($Input->Option('expected-revision'), FILTER_VALIDATE_INT);
        if ($this->Operation === 'import' && ($Expected === false || $Expected < 1)) {
            $Output->Writeln('Provide --expected-revision=N with N >= 1.', true); return 2;
        }
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        if ($Write) {
            $File = $UseDefault ? $this->InitialFile() : $File;
            if (!is_file($File) || filesize($File) > 524288) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Configuration import requires a JSON file up to 512 KiB.'),
                    'ender.config.import_file_invalid',
                    parameters: ['limit' => 512],
                );
            }
            $Document = json_decode(file_get_contents($File), true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($Document)) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Configuration import requires an object.'),
                    'ender.config.import_structure_invalid',
                );
            }
            if ($this->Operation === 'init') { $Document = ConfigurationDocument::InitialValues($Document, $Bootstrap); }
            ConfigurationDocument::Validate($Document);
            $Bootstrap->Database?->Validate($Document);
            if ($Bootstrap->Layout === 'tables' && in_array($Bootstrap->Backend, ['mysql', 'sqlite'], true)) { $Bootstrap->Schema->Validate($Document); }
        }
        $Storage = $Bootstrap->Open($this->Operation === 'init');
        try {
            if ($this->Operation === 'init') {
                $Storage->Initialize();
                if ($Storage->Store->Load($Bootstrap->Key)['revision'] !== 0) {
                    throw ExceptionMessages::Attach(
                        new \LogicException('Configuration already exists; use config:import with its expected revision.'),
                        'ender.config.initialization_conflict',
                    );
                }
            }
            if ($Write) {
                $Revision = $Storage->Store->Save($Bootstrap->Key, $Expected, $Document);
                $Output->Writeln('Configuration saved: backend=' . $Bootstrap->Backend . '; revision=' . $Revision . '.');
                return 0;
            }
            $Snapshot = $Storage->Store->Load($Bootstrap->Key);
            if ($Snapshot['revision'] === 0) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Configuration is missing; run config:init.'),
                    'ender.config.initialization_required',
                );
            }
            ConfigurationDocument::Validate($Snapshot['data']);
            if ($this->Operation === 'export') {
                $Json = json_encode($Snapshot['data'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
                $Mask = umask(0077);
                try { $Handle = @fopen($File, 'x'); } finally { umask($Mask); }
                if ($Handle === false) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Export destination must be a new writable file.'),
                        'ender.config.export_destination_invalid',
                    );
                }
                try {
                    if (fwrite($Handle, $Json) !== strlen($Json)) {
                        throw ExceptionMessages::Attach(
                            new \RuntimeException('Configuration export write failed.'),
                            'ender.config.export_write_failed',
                        );
                    }
                } finally { fclose($Handle); }
                $Output->Writeln('Configuration exported; protect this file because it may contain credentials.');
            }
            $Output->Writeln('Backend: ' . $Bootstrap->Backend . '; key: ' . $Bootstrap->Key . '; revision: ' . $Snapshot['revision']);
            return 0;
        } finally { $Storage->Close(); }
    }

    private function InitialFile(): string
    {
        $Preferred = $this->Root . '/config/bootstrap/configuration.initial.json';
        return file_exists($Preferred) || is_link($Preferred)
            ? $Preferred
            : $this->Root . '/resources/configuration.initial.json';
    }
}
