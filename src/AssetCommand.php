<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Asset\AssetPublisher;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Input\Input;
use GalacticShrine\Ender\Console\Output\OutputInterface;

readonly class AssetCommand implements CommandInterface
{
    public const OPERATIONS = ['install', 'publish', 'restore', 'prune'];

    public function __construct(private string $Root, private string $Operation) {}

    public function GetName(): string { return 'assets:' . $this->Operation; }

    public function GetDescription(): string
    {
        return match ($this->Operation) {
            'install' => 'Stage the declared asset sources outside the document root.',
            'publish' => 'Publish the staged assets and activate their private index.',
            'restore' => 'Restore a retained asset release by its identifier.',
            'prune' => 'Preview removal with --oldest=N and approve it with --confirm=TOKEN.',
        };
    }

    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        $Input = Input::Parse($Arguments);
        $Options = $this->Operation === 'prune' ? ['oldest', 'confirm'] : [];
        $Count = $this->Operation === 'restore' ? 1 : 0;
        if (count($Input->Arguments) !== $Count || array_diff(array_keys($Input->Options), $Options) !== []) {
            $Output->Writeln($this->GetDescription(), true);
            return 2;
        }
        $Publisher = new AssetPublisher($this->Root);
        switch ($this->Operation) {
            case 'install':
                $Output->Writeln('Assets staged: ' . $Publisher->Install());
                return 0;
            case 'publish':
                $Output->Writeln('Asset release: ' . $Publisher->Publish());
                return 0;
            case 'restore':
                $Output->Writeln('Asset release: ' . $Publisher->Restore($Input->Arguments[0]));
                return 0;
            case 'prune':
                $Oldest = filter_var($Input->Option('oldest', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $Confirm = $Input->Option('confirm');
                if ($Oldest === false || $Input->Option('oldest') === true || $Confirm === true) {
                    $Output->Writeln($this->GetDescription(), true);
                    return 2;
                }
                $Plan = $Publisher->Prune($Oldest, $Confirm);
                foreach ($Plan['releases'] as $Id) {
                    $Output->Writeln(($Plan['executed'] ? 'Removed release ' : 'Release to remove ') . $Id);
                }
                foreach ($Plan['files'] as $Path) {
                    $Output->Writeln(($Plan['executed'] ? 'Removed public/' : 'File to remove public/') . $Path);
                }
                foreach ($Plan['snapshots'] as $Hash) {
                    $Output->Writeln(($Plan['executed'] ? 'Removed snapshot ' : 'Snapshot to remove ') . $Hash);
                }
                foreach ($Plan['retained'] as $Path) {
                    $Output->Writeln('Retained modified file public/' . $Path);
                }
                if (!$Plan['executed'] && $Plan['releases'] !== []) {
                    $Output->Writeln('To approve: assets:prune --oldest=' . $Oldest . ' --confirm=' . $Plan['token']);
                }
                return 0;
        }
        return 2;
    }
}
