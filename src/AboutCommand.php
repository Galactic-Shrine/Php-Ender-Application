<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Output\OutputInterface;

final readonly class AboutCommand implements CommandInterface
{
    public function __construct(private Configuration $Configuration) {}
    public function GetName(): string { return 'about'; }
    public function GetDescription(): string { return 'Show application identity without credentials.'; }
    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        $Output->Writeln($this->Configuration->Get('framework.name', 'Ender application'));
        $Output->Writeln('Environment: ' . $this->Configuration->Environment);
        return 0;
    }
}
