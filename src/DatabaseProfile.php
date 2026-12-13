<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use Doctrine\DBAL\Connection;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;

/** Protected bootstrap data, never serialized into application settings or cache. */
final readonly class DatabaseProfile
{
    public function __construct(public string $Mode, private array $Parameters, public string $Parameter = 'doctrine.connection')
    {
        if (!in_array($Mode, ['shared', 'separate'], true) || preg_match('/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/D', $Parameter) !== 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid protected database profile.'),
                'ender.config.protected_profile_invalid',
            );
        }
    }
    public function Parameters(): array { return $this->Parameters; }
    public function Connect(): Connection { return ConnectionFactory::Create($this->Parameters); }

    public function Validate(array $Document): void
    {
        [$Domain, $Field] = explode('.', $this->Parameter);
        foreach ([$Document, ...array_values($Document['environments'] ?? [])] as $Scope) {
            if (array_key_exists($Field, $Scope['parameters'][$Domain] ?? [])) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Database coordinates belong to the environment, not application configuration.'),
                    'ender.config.protected_connection_in_document',
                );
            }
            foreach ($Scope['services'] ?? [] as $Id => $Definition) {
                if ($Id === Connection::class || ($Definition['class'] ?? null) === Connection::class
                    || ($Definition['factory'][0] ?? null) === ConnectionFactory::class) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('The bootstrap database connection cannot be replaced by stored services.'),
                        'ender.config.protected_connection_override',
                    );
                }
            }
        }
    }

    /** Explicit conversion only; refuse unknown definitions or a connection targeting different data. */
    public function Convert(array $Document, string $Root, string $Environment): array
    {
        ConfigurationDocument::Validate($Document);
        [$Domain, $Field] = explode('.', $this->Parameter);
        $ConvertScope = function (array $Scope) use ($Domain, $Field, $Root, $Environment): array {
            if (array_key_exists($Field, $Scope['parameters'][$Domain] ?? [])) {
                $Old = (new Configuration([], $Root, $Environment))->Resolve($Scope['parameters'][$Domain][$Field]);
                // Port values from environment references are strings; compare normalized coordinates.
                if (!is_array($Old) || $this->Normalize($Old) !== $this->Normalize($this->Parameters)) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Exported connection differs from the protected profile; prepare an explicit environment-specific export.'),
                        'ender.config.protected_connection_mismatch',
                    );
                }
                unset($Scope['parameters'][$Domain][$Field]);
            }
            if (isset($Scope['services'][Connection::class])) {
                $Definition = $Scope['services'][Connection::class];
                if (($Definition['factory'] ?? null) !== [ConnectionFactory::class, 'Create']
                    || ($Definition['arguments'] ?? null) !== [['parameter' => $this->Parameter]]
                    || array_diff(array_keys($Definition), ['factory', 'arguments', 'shared'])
                    || ($Definition['shared'] ?? true) !== true) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Unknown connection definition requires explicit conversion.'),
                        'ender.config.connection_conversion_required',
                    );
                }
                unset($Scope['services'][Connection::class]);
            }
            return $Scope;
        };
        $Document = $ConvertScope($Document);
        foreach ($Document['environments'] ?? [] as $Name => $Scope) { $Document['environments'][$Name] = $ConvertScope($Scope); }
        $this->Validate($Document);
        return $Document;
    }
    private function Normalize(array $Parameters): array
    {
        if (isset($Parameters['port'])) { $Parameters['port'] = (int)$Parameters['port']; }
        if (($Parameters['driver'] ?? null) === 'pdo_mysql') { $Parameters += ['charset' => 'utf8mb4', 'port' => 3306]; }
        ksort($Parameters);
        return $Parameters;
    }
}
