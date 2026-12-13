<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Application;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use GalacticShrine\Ender\Storage\DocumentCodec;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\Storage\RevisionAwareStoreInterface;

/** Native configuration tables. Dedicated connection, atomic CAS writes, consistent revision-checked reads. */
final class SqlConfigurationStore implements RevisionAwareStoreInterface
{
    private readonly bool $Mysql;
    private bool $SchemaChecked = false;

    public function __construct(private readonly Connection $Database, private readonly ConfigurationSchema $Schema = new ConfigurationSchema())
    {
        $Platform = $Database->getDatabasePlatform();
        if (!$Platform instanceof SQLitePlatform && !$Platform instanceof AbstractMySQLPlatform) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Configuration tables support SQLite and MySQL.'),
                'ender.config.table_backend_incompatible',
            );
        }
        $this->Mysql = $Platform instanceof AbstractMySQLPlatform;
        $this->AssertConnection();
    }

    private function Quote(string $Name): string { return $this->Database->quoteIdentifier($Name); }

    /** Only CREATE TABLE in the supplied existing database. Never ALTER/DROP/business schema operations. */
    public function SchemaPlan(): array
    {
        $this->AssertConnection();
        $Existing = $this->Database->createSchemaManager()->listTableNames();
        $Definitions = $this->Definitions();
        $HasRegistry = in_array('ender_configuration_schema', $Existing, true);
        $Owned = $HasRegistry ? $this->Database->fetchAllKeyValue('SELECT table_name, definition_hash FROM ender_configuration_schema') : [];
        $Plan = [];
        foreach ($Definitions as $Name => $Sql) {
            if (in_array($Name, $Existing, true)) {
                if (!$HasRegistry || !isset($Owned[$Name]) || !hash_equals(hash('sha256', $Sql), $Owned[$Name])) {
                    throw ExceptionMessages::Attach(
                        new \RuntimeException('Configuration table collision or schema change requires an explicit migration: ' . $Name),
                        'ender.config.storage_layout_conflict',
                    );
                }
            } else { $Plan[$Name] = $Sql; }
        }
        return $Plan;
    }

    public function InitializeSchema(): void
    {
        $Plan = $this->SchemaPlan(); // Preflight every name before the first DDL (MySQL DDL is not transactional).
        foreach ($Plan as $Name => $Sql) {
            $this->Database->executeStatement($Sql);
            $this->Database->insert('ender_configuration_schema', ['table_name' => $Name, 'definition_hash' => hash('sha256', $Sql)]);
        }
        $this->SchemaChecked = true;
    }

    private function CheckSchema(): void
    {
        if (!$this->SchemaChecked) {
            if ($this->SchemaPlan() !== []) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Configuration tables require explicit initialization.'),
                    'ender.config.initialization_required',
                );
            }
            $this->SchemaChecked = true;
        }
    }

    private function Definitions(): array
    {
        $Text = $this->Mysql ? 'LONGTEXT' : 'TEXT';
        $Json = $this->Mysql ? 'JSON' : 'TEXT';
        $Key = $this->Mysql ? 'VARBINARY(100)' : 'TEXT COLLATE BINARY';
        $Suffix = $this->Mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $Definitions = [
            'ender_configuration_schema' => 'CREATE TABLE ender_configuration_schema (table_name VARCHAR(64) PRIMARY KEY NOT NULL, definition_hash CHAR(64) NOT NULL)' . $Suffix,
            'ender_configuration' => "CREATE TABLE ender_configuration (document_key $Key PRIMARY KEY NOT NULL, revision BIGINT NOT NULL CHECK (revision > 0), structure $Json NOT NULL)" . $Suffix,
        ];
        foreach ($this->Schema->Tables() as $Name => $Fields) {
            $Columns = ["_document $Key NOT NULL", '_position BIGINT NOT NULL', "_scope $Text NOT NULL", "_entry $Text NOT NULL", "_fields $Json NOT NULL"];
            foreach ($Fields as $Field => $Type) {
                $SqlType = match (ltrim($Type, '?')) { 'string' => $Text, 'bool' => 'BOOLEAN', 'int' => 'BIGINT', 'float' => 'DOUBLE', 'json', 'json_value' => $Json };
                $Columns[] = $this->Quote($Field) . ' ' . $SqlType . ' NULL';
            }
            $Definitions[$Name] = 'CREATE TABLE ' . $this->Quote($Name) . ' (' . implode(', ', $Columns) . ', PRIMARY KEY (_document, _position))' . $Suffix;
        }
        return $Definitions;
    }

    public function Revision(string $Key): int
    {
        DocumentCodec::CheckKey($Key);
        $this->AssertConnection();
        $Value = $this->Database->fetchOne('SELECT revision FROM ender_configuration WHERE document_key = ?', [$Key]);
        if ($Value === false) { return 0; }
        $Revision = filter_var($Value, FILTER_VALIDATE_INT);
        if ($Revision === false || $Revision < 1) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid configuration revision.'),
                'ender.config.revision_invalid',
            );
        }
        return $Revision;
    }

    public function Load(string $Key): array
    {
        DocumentCodec::CheckKey($Key);
        $this->AssertConnection();
        $this->CheckSchema();
        // No read transaction: compare revisions around the complete read even on READ COMMITTED.
        for ($Attempt = 0; $Attempt < 3; $Attempt++) {
            $Meta = $this->Database->fetchAssociative('SELECT revision, structure FROM ender_configuration WHERE document_key = ?', [$Key]);
            if ($Meta === false) { return ['revision' => 0, 'data' => []]; }
            $Revision = filter_var($Meta['revision'], FILTER_VALIDATE_INT);
            if ($Revision === false || $Revision < 1) {
                throw ExceptionMessages::Attach(
                    new \RuntimeException('Invalid configuration revision.'),
                    'ender.config.revision_invalid',
                );
            }
            $Rows = [];
            foreach ($this->Schema->Tables() as $Name => $Fields) {
                $Rows[$Name] = $this->Database->fetchAllAssociative('SELECT * FROM ' . $this->Quote($Name) . ' WHERE _document = ? ORDER BY _position', [$Key]);
            }
            if ($this->Revision($Key) !== $Revision) { continue; }
            $Document = $this->Assemble(DocumentCodec::Decode($Meta['structure']), $Rows);
            $this->Schema->Validate($Document);
            return ['revision' => $Revision, 'data' => $Document];
        }
        throw StorageConflictException::ForPublicMessage('ender.storage.configuration_read_conflict', 'The configuration changed while it was being read.', 'Configuration changed repeatedly while reading.');
    }

    public function Save(string $Key, int $ExpectedRevision, array $Data): int
    {
        DocumentCodec::CheckRevision($ExpectedRevision);
        return $this->Write($Key, $ExpectedRevision, $ExpectedRevision + 1, $Data);
    }

    /** Import into an absent document only; retains the source revision without deleting its source. */
    public function ImportSnapshot(string $Key, int $Revision, array $Data): int
    {
        DocumentCodec::CheckRevision($Revision);
        if ($Revision < 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('A migration requires a positive source revision.'),
                'ender.config.migration_revision_invalid',
            );
        }
        return $this->Write($Key, 0, $Revision, $Data);
    }

    private function Write(string $Key, int $ExpectedRevision, int $Revision, array $Data): int
    {
        DocumentCodec::CheckKey($Key);
        $this->AssertConnection();
        $this->Schema->Validate($Data);
        [$Structure, $Rows] = $this->Split($Data);
        $this->CheckSchema();
        $this->Database->beginTransaction();
        try {
            if ($ExpectedRevision === 0) {
                try { $this->Database->insert('ender_configuration', ['document_key' => $Key, 'revision' => $Revision, 'structure' => DocumentCodec::Encode($Structure)]); }
                catch (UniqueConstraintViolationException $Error) { throw StorageConflictException::ForPublicMessage('ender.storage.configuration_exists', 'This configuration already exists.', 'Configuration already exists.', 0, $Error); }
            } else {
                $Changed = $this->Database->executeStatement('UPDATE ender_configuration SET revision = ?, structure = ? WHERE document_key = ? AND revision = ?',
                    [$Revision, DocumentCodec::Encode($Structure), $Key, $ExpectedRevision]);
                if ($Changed !== 1) { throw StorageConflictException::ForPublicMessage('ender.storage.configuration_write_conflict', 'The configuration has changed. Reload it and retry.', 'Configuration changed concurrently.'); }
            }
            foreach ($this->Schema->Tables() as $Table => $Fields) {
                $this->Database->executeStatement('DELETE FROM ' . $this->Quote($Table) . ' WHERE _document = ?', [$Key]);
                foreach ($Rows[$Table] ?? [] as $Position => $Row) {
                    $Values = ['_document' => $Key, '_position' => $Position, '_scope' => $Row['scope'], '_entry' => (string)$Row['entry'], '_fields' => DocumentCodec::Encode(array_keys($Row['values']))];
                    $Types = ['_position' => ParameterType::INTEGER];
                    foreach ($Row['values'] as $Field => $Value) {
                        $Type = ltrim($Fields[$Field], '?');
                        $Values[$Field] = $Value === null ? null : match ($Type) {
                            'json' => DocumentCodec::Encode($Value),
                            'json_value' => json_encode($Value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES),
                            'bool' => (int)$Value, default => $Value,
                        };
                        $Types[$Field] = $Value === null ? ParameterType::NULL : (in_array($Type, ['int', 'bool'], true) ? ParameterType::INTEGER : ParameterType::STRING);
                    }
                    // DBAL insert does not quote field identifiers (e.g. "order").
                    $Sql = 'INSERT INTO ' . $this->Quote($Table) . ' (' . implode(', ', array_map($this->Quote(...), array_keys($Values))) . ') VALUES (' . implode(', ', array_fill(0, count($Values), '?')) . ')';
                    $this->Database->executeStatement($Sql, array_values($Values), array_map(static fn ($Name) => $Types[$Name] ?? ParameterType::STRING, array_keys($Values)));
                }
            }
            $this->Database->commit();
        } catch (\Throwable $Error) {
            $this->Database->rollBack();
            throw $Error;
        }
        return $Revision;
    }

    private function Split(array $Data): array
    {
        $Structure = ['keys' => array_keys($Data), 'scopes' => []];
        $Rows = [];
        foreach (['' => $Data] + ($Data['environments'] ?? []) as $Scope => $Sections) {
            $Shape = [];
            foreach ($Sections as $Section => $Entries) {
                if (in_array($Section, ['schema', 'environments'], true)) { continue; }
                $Shape[$Section] = array_keys($Entries);
                foreach ($Entries as $Entry => $Values) {
                    [$Table, $Fields] = match ($Section) {
                        'parameters' => ['package_' . $Entry, $Values],
                        'routes' => ['package_routing', $Values], 'services' => ['package_services', $Values],
                        'modules' => ['package_modules', ['enabled' => $Values]],
                        'commands' => ['package_commands', ['service' => $Values]],
                        'recipes' => ['package_recipes', ['definition' => $Values]],
                    };
                    $Rows[$Table][] = ['scope' => $Scope, 'entry' => $Entry, 'values' => $Fields];
                }
            }
            $Structure['scopes'][$Scope] = $Shape;
        }
        return [$Structure, $Rows];
    }

    private function Assemble(array $Structure, array $Rows): array
    {
        $Index = [];
        foreach ($Rows as $Table => $Entries) {
            $Types = $this->Schema->Tables()[$Table];
            foreach ($Entries as $Row) {
                $Fields = [];
                foreach (DocumentCodec::Decode($Row['_fields']) as $Field) {
                    if (!array_key_exists($Field, $Types) || !array_key_exists($Field, $Row)) {
                        throw ExceptionMessages::Attach(
                            new \RuntimeException('Invalid configuration column presence.'),
                            'ender.config.stored_record_incomplete',
                        );
                    }
                    $Raw = $Row[$Field];
                    $Fields[$Field] = $Raw === null ? null : match (ltrim($Types[$Field], '?')) {
                        'json' => DocumentCodec::Decode($Raw), 'json_value' => json_decode($Raw, true, 64, JSON_THROW_ON_ERROR), 'bool' => $this->Boolean($Raw),
                        'int' => $this->Integer($Raw), 'float' => (float)$Raw, 'string' => $Raw,
                    };
                }
                $Index[$Table][$Row['_scope']][$Row['_entry']] = $Fields;
            }
        }
        $Scopes = [];
        foreach ($Structure['scopes'] as $Scope => $Shape) {
            $Scopes[$Scope] = [];
            foreach ($Shape as $Section => $Keys) {
                $Scopes[$Scope][$Section] = [];
                foreach ($Keys as $Key) {
                    $Table = match ($Section) { 'parameters' => 'package_' . $Key, 'routes' => 'package_routing', default => 'package_' . $Section };
                    if (!isset($Index[$Table][$Scope][$Key])) {
                        throw ExceptionMessages::Attach(
                            new \RuntimeException('Missing configuration row.'),
                            'ender.config.stored_record_incomplete',
                        );
                    }
                    $Values = $Index[$Table][$Scope][$Key];
                    $Scopes[$Scope][$Section][$Key] = match ($Section) {
                        'modules' => $Values['enabled'], 'commands' => $Values['service'], 'recipes' => $Values['definition'], default => $Values,
                    };
                }
            }
        }
        $Base = $Scopes[''];
        unset($Scopes['']);
        $Document = [];
        foreach ($Structure['keys'] as $Key) { $Document[$Key] = match ($Key) { 'schema' => 1, 'environments' => $Scopes, default => $Base[$Key] }; }
        return $Document;
    }

    private function Boolean(mixed $Value): bool
    {
        if (!in_array($Value, [0, 1, '0', '1', false, true], true)) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid persisted boolean.'),
                'ender.config.schema_value_invalid',
            );
        }
        return (bool)$Value;
    }
    private function Integer(mixed $Value): int
    {
        $Int = filter_var($Value, FILTER_VALIDATE_INT);
        if ($Int === false) {
            throw ExceptionMessages::Attach(
                new \RuntimeException('Invalid persisted integer.'),
                'ender.config.schema_value_invalid',
            );
        }
        return $Int;
    }
    private function AssertConnection(): void
    {
        if (!$this->Database->isAutoCommit() || $this->Database->isTransactionActive()) {
            throw ExceptionMessages::Attach(
                new \LogicException('Configuration storage requires its own autocommit connection.'),
                'ender.config.storage_transaction_incompatible',
            );
        }
        $Native = $this->Database->getNativeConnection();
        if ($Native instanceof \PDO && ($Native->inTransaction() || $this->Mysql && !(bool)$Native->getAttribute(\PDO::ATTR_AUTOCOMMIT))) {
            throw ExceptionMessages::Attach(
                new \LogicException('Configuration storage cannot join a caller transaction.'),
                'ender.config.storage_transaction_incompatible',
            );
        }
    }
}
