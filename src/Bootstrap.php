<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\DotEnv\DotEnv;
use GalacticShrine\Ender\Storage\JsonStore;
use GalacticShrine\Ender\Storage\YamlStore;
use GalacticShrine\Ender\Storage\DocumentCodec;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\DoctrineDbal\DocumentStore;

/** Only the coordinates needed to read the configuration live outside its store. */
final readonly class Bootstrap
{
    public function __construct(
        public string $Root, public string $Environment, public string $Backend,
        public string $Key, public string $Path = '', private array $Connection = [], public bool $CacheEnabled = true,
        public string $Layout = 'documents', public ?DatabaseProfile $Database = null,
        public ConfigurationSchema $Schema = new ConfigurationSchema(),
    ) {
        if (!is_dir($Root) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Environment) !== 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid application directory or environment.'),
                'ender.config.application_location_invalid',
            );
        }
        if (!in_array($Backend, ['mysql', 'sqlite', 'json', 'yaml'], true)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Set ENDER_CONFIG_BACKEND to mysql, sqlite, json or yaml.'),
                'ender.config.backend_invalid',
            );
        }
        DocumentCodec::CheckKey($Key);
        if (!in_array($Layout, ['documents', 'tables'], true)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('ENDER_CONFIG_LAYOUT requires documents or tables.'),
                'ender.config.layout_invalid',
            );
        }
    }

    public static function FromDirectory(string $Root): self
    {
        (new DotEnv())->BootEnv($Root);
        $Read = static function (string $Name, ?string $Default = null): string {
            $Value = $_SERVER[$Name] ?? $_ENV[$Name] ?? getenv($Name);
            if ($Value === false || $Value === null) { $Value = $Default; }
            if (!is_string($Value)) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Missing bootstrap variable: ' . $Name),
                    'ender.config.environment_value_missing',
                );
            }
            return $Value;
        };
        $Backend = $Read('ENDER_CONFIG_BACKEND');
        $Path = $Read('ENDER_CONFIG_PATH', $Backend === 'sqlite' ? 'var/storage/config.sqlite' : 'var/config');
        if (!str_starts_with($Path, '/') && preg_match('/\A[A-Za-z]:[\/\\\\]/', $Path) !== 1) {
            $Path = $Root . '/' . $Path;
        }
        $Connection = [];
        if ($Backend === 'mysql') {
            $Port = filter_var($Read('DB_PORT', '3306'), FILTER_VALIDATE_INT);
            if ($Port === false || $Port < 1 || $Port > 65535) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('Invalid DB_PORT.'),
                    'ender.config.connection_port_invalid',
                );
            }
            $Connection = ['driver' => 'pdo_mysql', 'host' => $Read('DB_HOST'), 'port' => $Port,
                'dbname' => $Read('DB_NAME'), 'user' => $Read('DB_USER'), 'password' => $Read('DB_PASSWORD'), 'charset' => 'utf8mb4'];
        } elseif ($Backend === 'sqlite') {
            $Connection = ['driver' => 'pdo_sqlite', 'path' => $Path];
        }
        $Cache = filter_var($Read('ENDER_CONFIG_CACHE', '1'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($Cache === null) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('ENDER_CONFIG_CACHE requires a boolean.'),
                'ender.config.cache_setting_invalid',
            );
        }
        $Layout = $Read('ENDER_CONFIG_LAYOUT', 'documents'); // Existing installations never switch implicitly.
        $Mode = $Read('ENDER_CONFIG_DATABASE_MODE', $Layout === 'tables' && $Connection !== [] ? 'shared' : '');
        $Profile = null;
        if ($Mode !== '') {
            if (!in_array($Mode, ['shared', 'separate'], true)) {
                throw ExceptionMessages::Attach(
                    new \InvalidArgumentException('ENDER_CONFIG_DATABASE_MODE requires shared or separate.'),
                    'ender.config.database_mode_invalid',
                );
            }
            if ($Mode === 'shared') {
                if ($Connection === []) {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Shared mode requires an SQL configuration backend.'),
                        'ender.config.shared_storage_incompatible',
                    );
                }
                $Business = $Connection;
            } else {
                $Prefix = $Read('ENDER_DATABASE_PREFIX', 'APP_DB');
                if (preg_match('/\A[A-Z][A-Z0-9_]*\z/D', $Prefix) !== 1 || $Prefix === 'DB') {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Invalid separate database environment prefix.'),
                        'ender.config.connection_prefix_invalid',
                    );
                }
                $Driver = $Read($Prefix . '_DRIVER', 'pdo_mysql');
                if ($Driver === 'pdo_mysql') {
                    $Port = filter_var($Read($Prefix . '_PORT', '3306'), FILTER_VALIDATE_INT);
                    if ($Port === false || $Port < 1 || $Port > 65535) {
                        throw ExceptionMessages::Attach(
                            new \InvalidArgumentException('Invalid business database port.'),
                            'ender.config.connection_port_invalid',
                        );
                    }
                    $Business = ['driver' => $Driver, 'host' => $Read($Prefix . '_HOST'), 'port' => $Port,
                        'dbname' => $Read($Prefix . '_NAME'), 'user' => $Read($Prefix . '_USER'), 'password' => $Read($Prefix . '_PASSWORD'), 'charset' => $Read($Prefix . '_CHARSET', 'utf8mb4')];
                    if ($Backend === 'mysql' && $Business['host'] === $Connection['host'] && $Business['port'] === $Connection['port'] && $Business['dbname'] === $Connection['dbname']) {
                        throw ExceptionMessages::Attach(
                            new \InvalidArgumentException('Separate mode requires different database targets.'),
                            'ender.config.memory_storage_option_invalid',
                        );
                    }
                } elseif ($Driver === 'pdo_sqlite') {
                    $Memory = filter_var($Read($Prefix . '_MEMORY', '0'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($Memory === null) {
                        throw ExceptionMessages::Attach(
                            new \InvalidArgumentException('SQLite memory requires a boolean.'),
                            'ender.config.memory_storage_options_conflict',
                        );
                    }
                    if ($Memory) {
                        if ($Read($Prefix . '_PATH', '') !== '') {
                            throw ExceptionMessages::Attach(
                                new \InvalidArgumentException('SQLite memory and file path are mutually exclusive.'),
                                'ender.config.separate_storage_conflict',
                            );
                        }
                        $Business = ['driver' => $Driver, 'memory' => true];
                    } else {
                        $BusinessPath = $Read($Prefix . '_PATH');
                        if (!str_starts_with($BusinessPath, '/') && preg_match('/\A[A-Za-z]:[\/\\\\]/', $BusinessPath) !== 1) { $BusinessPath = $Root . '/' . $BusinessPath; }
                        $Business = ['driver' => $Driver, 'path' => $BusinessPath];
                        if ($Backend === 'sqlite' && (realpath($BusinessPath) ?: $BusinessPath) === (realpath($Path) ?: $Path)) {
                            throw ExceptionMessages::Attach(
                                new \InvalidArgumentException('Separate mode requires different database targets.'),
                                'ender.config.separate_storage_conflict',
                            );
                        }
                    }
                } else {
                    throw ExceptionMessages::Attach(
                        new \InvalidArgumentException('Unsupported business database driver.'),
                        'ender.config.database_backend_invalid',
                    );
                }
            }
            $Profile = new DatabaseProfile($Mode, $Business, $Read('ENDER_DATABASE_PARAMETER', 'doctrine.connection'));
        }
        $Provider = $Read('ENDER_CONFIG_SCHEMA', '');
        if ($Provider !== '' && !is_subclass_of($Provider, ConfigurationSchemaProvider::class)) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Invalid configuration schema provider.'),
                'ender.config.schema_provider_invalid',
            );
        }
        $Schema = new ConfigurationSchema($Provider === '' ? [] : $Provider::Packages());
        return new self($Root, $Read('APP_ENV', 'dev'), $Backend, $Read('ENDER_CONFIG_KEY', 'application'), $Path, $Connection, $Cache, $Layout, $Profile, $Schema);
    }

    public function Cache(): ?ConfigurationCache
    {
        if (!$this->CacheEnabled || !in_array($this->Backend, ['mysql', 'sqlite'], true)) { return null; }
        $Source = $this->Connection;
        unset($Source['password']);
        $Identity = json_encode([realpath($this->Root), $this->Environment, $this->Backend, $this->Key, $this->Path, $Source,
            $this->Layout, $this->Schema->Fingerprint(), $this->Database?->Mode, $this->Database?->Parameter], JSON_THROW_ON_ERROR);
        return new ConfigurationCache($this->Root . '/var/cache/' . $this->Environment . '/configuration', $Identity);
    }

    /** Used only by an explicit initial import; never lazily resolved by the running application. */
    public function ConnectionParameters(): array { return $this->Connection; }

    /** Runtime documents such as profiler history; application settings must continue using Open(). */
    public function OpenDocuments(bool $Initialize = false): ConfigurationStorage
    {
        // Keep the selected backend/connection, independently of the typed configuration layout.
        // SQL provisioning remains explicit through ConfigurationStorage::Initialize().
        return (new self($this->Root, $this->Environment, $this->Backend, $this->Key, $this->Path, $this->Connection, $this->CacheEnabled))->Open($Initialize);
    }

    public function Open(bool $Initialize = false): ConfigurationStorage
    {
        if ($this->Backend !== 'mysql') {
            $Directory = $this->Backend === 'sqlite' ? dirname($this->Path) : $this->Path;
            if ($Initialize && !is_dir($Directory) && !mkdir($Directory, 0700, true) && !is_dir($Directory)) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Cannot create configuration storage directory.'),
                    'ender.config.storage_create_failed',
                );
            }
            if (!is_dir($Directory) || (!$Initialize && $this->Backend === 'sqlite' && !is_file($this->Path))) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Configuration storage is not initialized. Run config:init explicitly.'),
                    'ender.config.initialization_required',
                );
            }
        }
        if ($this->Backend === 'json' || $this->Backend === 'yaml') {
            $Store = $this->Backend === 'json' ? new JsonStore($this->Path) : new YamlStore($this->Path);
            return new ConfigurationStorage($this->Database === null ? $Store : new ProtectedConfigurationStore($Store, $this->Database));
        }
        if (!class_exists(ConnectionFactory::class)) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('SQL configuration requires optional ender/doctrine-dbal.'),
                'ender.config.backend_unavailable',
            );
        }
        $Connection = ConnectionFactory::Create($this->Connection);
        try {
            $Store = $this->Layout === 'tables' ? new SqlConfigurationStore($Connection, $this->Schema) : new DocumentStore($Connection);
            return new ConfigurationStorage($this->Database === null ? $Store : new ProtectedConfigurationStore($Store, $this->Database), static fn () => $Connection->close());
        }
        catch (\Throwable $Error) { $Connection->close(); throw $Error; }
    }
}
