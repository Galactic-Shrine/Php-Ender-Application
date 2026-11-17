<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Output\OutputInterface;

/** Copies application assets, without a Node dependency or any cache/data deletion. */
final readonly class AssetInstallCommand implements CommandInterface
{
    public function __construct(private string $Root) {}
    public function GetName(): string { return 'assets:install'; }
    public function GetDescription(): string { return 'Copy assets/ into public/assets/.'; }
    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        if ($Arguments !== []) { $Output->Writeln('assets:install takes no arguments.', true); return 2; }
        $Source = $this->Root . '/assets';
        $Target = $this->Root . '/public/assets';
        if (!is_dir($Source) || !is_dir($this->Root . '/public')) {
            $Output->Writeln('This application has no web assets.');
            return 0;
        }
        foreach ([$Source, $this->Root . '/public', $Target] as $Path) {
            if (is_link($Path)) { throw new \RuntimeException('Linked asset directories are not supported.'); }
        }
        $Files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($Source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST) as $File) {
            if ($File->isLink()) { throw new \RuntimeException('Linked source assets are not supported.'); }
            $Destination = $Target . '/' . substr($File->getPathname(), strlen($Source) + 1);
            if (is_link($Destination)) { throw new \RuntimeException('Linked destination assets are not supported.'); }
            $Files[] = [$File->getPathname(), $Destination, $File->isDir()];
        }
        if (!is_dir($Target) && !mkdir($Target, 0755, true)) { throw new \RuntimeException('Cannot create public assets.'); }
        $Count = 0;
        foreach ($Files as [$From, $To, $Directory]) {
            if ($Directory) {
                if (!is_dir($To) && !mkdir($To, 0755, true)) { throw new \RuntimeException('Cannot create asset directory.'); }
            } else {
                if (!copy($From, $To)) { throw new \RuntimeException('Cannot copy asset.'); }
                ++$Count;
            }
        }
        $Output->Writeln('Assets installed: ' . $Count);
        return 0;
    }
}
