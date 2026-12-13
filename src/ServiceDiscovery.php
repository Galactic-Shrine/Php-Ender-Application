<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use FilesystemIterator;
use GalacticShrine\Ender\DependencyInjection\Container;
use GalacticShrine\Translation\Contracts\ExceptionMessages;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/** Discovers instantiable application classes in explicitly selected PSR-4 directories. */
final class ServiceDiscovery
{
    /**
     * @param array<string, string> $Paths Namespace prefixes mapped to project-relative paths.
     * @return array<class-string, ReflectionClass>
     */
    public static function Register(string $ProjectDirectory, array $Paths, Container $Services): array
    {
        $Classes = [];
        if ($Paths === []) { return $Classes; }
        $Root = realpath($ProjectDirectory);
        if ($Root === false || !is_dir($Root)) { self::InvalidScope('The project directory does not exist.'); }
        $Root = rtrim(str_replace('\\', '/', $Root), '/');
        foreach ($Paths as $Namespace => $Path) {
            if (!is_string($Namespace) || !preg_match('/\A(?:[a-zA-Z_][a-zA-Z0-9_]*\\\\)+\z/D', $Namespace)
                || !is_string($Path) || !preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~D', $Path)) {
                self::InvalidScope('Discovery requires a namespace prefix and a project-relative directory.');
            }
            $Directory = $Root . '/' . $Path;
            if (!file_exists($Directory) && !is_link($Directory)) { continue; }
            if (!is_dir($Directory) || is_link($Directory) || self::Normalize(realpath($Directory)) !== self::Normalize($Directory)) {
                self::InvalidScope('Discovery directory must be physically inside the project: ' . $Path);
            }
            $Files = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($Directory, FilesystemIterator::SKIP_DOTS),
                static function (SplFileInfo $File): bool {
                    if ($File->isLink() || self::Normalize($File->getRealPath()) !== self::Normalize($File->getPathname())) {
                        return false;
                    }
                    return $File->isDir()
                        ? preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/D', $File->getFilename()) === 1
                        : $File->isFile() && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\.php\z/D', $File->getFilename()) === 1;
                },
            );
            foreach (new RecursiveIteratorIterator($Files) as $File) {
                $Relative = substr(str_replace('\\', '/', $File->getPathname()), strlen($Directory) + 1, -4);
                $Class = $Namespace . str_replace('/', '\\', $Relative);
                if (!class_exists($Class)) { continue; }
                $Reflection = new ReflectionClass($Class);
                if ($Reflection->getName() === $Class && $Reflection->isInstantiable()
                    && self::Normalize($Reflection->getFileName()) === self::Normalize($File->getPathname())) {
                    $Classes[$Class] = $Reflection;
                }
            }
        }
        ksort($Classes, SORT_STRING);
        foreach ($Classes as $Class) { $Services->Autowire($Class); }
        return $Classes;
    }

    private static function Normalize(string|false $Path): string
    {
        $Path = $Path === false ? '' : str_replace('\\', '/', $Path);
        return PHP_OS_FAMILY === 'Windows' ? strtolower($Path) : $Path;
    }

    private static function InvalidScope(string $Diagnostic): never
    {
        throw ExceptionMessages::Attach(
            new \InvalidArgumentException($Diagnostic),
            'ender.config.discovery_scope_invalid',
        );
    }
}
