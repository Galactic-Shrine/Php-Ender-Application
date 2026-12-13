<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Input\Input;
use GalacticShrine\Ender\Console\Output\OutputInterface;

/** An exported source stays untouched. Plan by default; an explicit execution targets an absent key only. */
final readonly class ConfigurationMigrationCommand implements CommandInterface
{
    public function __construct(private string $Root) {}
    public function GetName(): string { return 'config:migrate'; }
    public function GetDescription(): string { return 'Plan a legacy export conversion: --file=JSON --source-revision=N [--execute]. No source deletion or environment edits.'; }
    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        $Input = Input::Parse($Arguments);
        $File = $Input->Option('file');
        $Revision = filter_var($Input->Option('source-revision'), FILTER_VALIDATE_INT);
        if ($Input->Arguments !== [] || array_diff(array_keys($Input->Options), ['file', 'source-revision', 'execute'])
            || !is_string($File) || $Revision === false || $Revision < 1
            || ($Input->Option('execute') !== null && $Input->Option('execute') !== true)) {
            $Output->Writeln($this->GetDescription(), true); return 2;
        }
        if (!is_file($File) || filesize($File) > 524288) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Provide an exported JSON document up to 512 KiB.'),
                'ender.config.migration_export_required',
                parameters: ['limit' => 512],
            );
        }
        $Original = file_get_contents($File);
        $Document = json_decode($Original, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($Document)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid exported configuration.'),
                'ender.config.migration_export_invalid',
            );
        }
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        if ($Bootstrap->Layout !== 'tables' || $Bootstrap->Database === null) {
            throw ExceptionMessages::Attach(
                new \LogicException('Select tables and a protected database mode in the target environment.'),
                'ender.config.migration_target_incompatible',
            );
        }
        $Document = $Bootstrap->Database->Convert($Document, $this->Root, $Bootstrap->Environment);
        $Bootstrap->Schema->Validate($Document);
        $Storage = $Bootstrap->Open();
        try {
            $Plan = $Storage->Store->SchemaPlan();
            if (!isset($Plan['ender_configuration']) && $Storage->Store->Revision($Bootstrap->Key) !== 0) {
                throw \GalacticShrine\Ender\Storage\Exception\StorageConflictException::ForPublicMessage(
                    'ender.storage.migration_target_exists',
                    'The configuration migration target already exists.',
                    'Migration target already exists; no schema or configuration was changed.',
                );
            }
            $Output->Writeln('Configuration migration: ' . count($Plan) . ' tables to create; source revision=' . $Revision . '; export SHA256=' . hash('sha256', $Original));
            foreach (array_keys($Plan) as $Name) { $Output->Writeln('Create: ' . $Name); }
            if ($Input->Option('execute') !== true) { $Output->Writeln('Plan only. No configuration, schema or environment was written.'); return 0; }
            $Storage->Initialize();
            $Storage->Store->ImportSnapshot($Bootstrap->Key, $Revision, $Document);
            $Actual = $Storage->Store->Load($Bootstrap->Key);
            if ($Actual['revision'] !== $Revision || !ConfigurationComparison::Equivalent($Actual['data'], $Document)) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Migration verification failed; source export retained. Do not switch the active environment.'),
                    'ender.config.migration_verification_failed',
                );
            }
            $Output->Writeln('Configuration migrated and compared; source export and environment unchanged.');
            return 0;
        } finally { $Storage->Close(); }
    }
}
