<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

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
    ) {
        if (!is_dir($Root) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $Environment) !== 1) {
            throw new \InvalidArgumentException('Invalid application directory or environment.');
        }
        if (!in_array($Backend, ['mysql', 'sqlite', 'json', 'yaml'], true)) {
            throw new \InvalidArgumentException('Set ENDER_CONFIG_BACKEND to mysql, sqlite, json or yaml.');
        }
        DocumentCodec::CheckKey($Key);
    }

    public static function FromDirectory(string $Root): self
    {
        (new DotEnv())->BootEnv($Root);
        $Read = static function (string $Name, ?string $Default = null): string {
            $Value = $_SERVER[$Name] ?? $_ENV[$Name] ?? getenv($Name);
            if ($Value === false || $Value === null) { $Value = $Default; }
            if (!is_string($Value)) { throw new \RuntimeException('Missing bootstrap variable: ' . $Name); }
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
            if ($Port === false || $Port < 1 || $Port > 65535) { throw new \InvalidArgumentException('Invalid DB_PORT.'); }
            $Connection = ['driver' => 'pdo_mysql', 'host' => $Read('DB_HOST'), 'port' => $Port,
                'dbname' => $Read('DB_NAME'), 'user' => $Read('DB_USER'), 'password' => $Read('DB_PASSWORD'), 'charset' => 'utf8mb4'];
        } elseif ($Backend === 'sqlite') {
            $Connection = ['driver' => 'pdo_sqlite', 'path' => $Path];
        }
        $Cache = filter_var($Read('ENDER_CONFIG_CACHE', '1'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($Cache === null) { throw new \InvalidArgumentException('ENDER_CONFIG_CACHE requires a boolean.'); }
        return new self($Root, $Read('APP_ENV', 'dev'), $Backend, $Read('ENDER_CONFIG_KEY', 'application'), $Path, $Connection, $Cache);
    }

    public function Cache(): ?ConfigurationCache
    {
        if (!$this->CacheEnabled || !in_array($this->Backend, ['mysql', 'sqlite'], true)) { return null; }
        $Source = $this->Connection;
        unset($Source['password']);
        $Identity = json_encode([realpath($this->Root), $this->Environment, $this->Backend, $this->Key, $this->Path, $Source], JSON_THROW_ON_ERROR);
        return new ConfigurationCache($this->Root . '/var/cache/' . $this->Environment . '/configuration', $Identity);
    }

    /** Used only by an explicit initial import; never lazily resolved by the running application. */
    public function ConnectionParameters(): array { return $this->Connection; }

    public function Open(bool $Initialize = false): ConfigurationStorage
    {
        if ($this->Backend !== 'mysql') {
            $Directory = $this->Backend === 'sqlite' ? dirname($this->Path) : $this->Path;
            if ($Initialize && !is_dir($Directory) && !mkdir($Directory, 0700, true) && !is_dir($Directory)) {
                throw new \RuntimeException('Cannot create configuration storage directory.');
            }
            if (!is_dir($Directory) || (!$Initialize && $this->Backend === 'sqlite' && !is_file($this->Path))) {
                throw new \RuntimeException('Configuration storage is not initialized. Run config:init explicitly.');
            }
        }
        if ($this->Backend === 'json' || $this->Backend === 'yaml') {
            return new ConfigurationStorage($this->Backend === 'json' ? new JsonStore($this->Path) : new YamlStore($this->Path));
        }
        if (!class_exists(ConnectionFactory::class)) {
            throw new \RuntimeException('SQL configuration requires optional ender/doctrine-dbal.');
        }
        $Connection = ConnectionFactory::Create($this->Connection);
        try { return new ConfigurationStorage(new DocumentStore($Connection), static fn () => $Connection->close()); }
        catch (\Throwable $Error) { $Connection->close(); throw $Error; }
    }
}
