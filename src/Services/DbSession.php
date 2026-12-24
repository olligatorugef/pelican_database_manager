<?php

namespace Xolli\DatabaseManager\Services;

use App\Models\Database;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;

/**
 * A connection to one server database, opened with that database's own user.
 * MySQL's grants therefore keep every query inside this database, whatever is typed.
 */
final class DbSession
{
    private ?Connection $connection = null;

    public function __construct(public readonly Database $database) {}

    public function connection(): Connection
    {
        if ($this->connection) {
            return $this->connection;
        }

        $host = $this->database->host;
        if (!$host) {
            throw new RuntimeException(trans('database-manager::strings.errors.no_host'));
        }

        try {
            $connection = DB::build([
                'driver' => 'mysql',
                'host' => $host->host,
                'port' => $host->port,
                'database' => $this->database->database,
                'username' => $this->database->username,
                'password' => $this->database->password,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'strict' => false,
                'options' => [
                    PDO::ATTR_TIMEOUT => max(1, (int) config('database-manager.connect_timeout', 5)),
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ],
            ]);
            $connection->getPdo();
        } catch (PDOException $e) {
            throw new RuntimeException(self::explain($e, $this->database));
        }

        $timeout = (int) config('database-manager.query_timeout', 30);
        if ($timeout > 0) {
            try {
                // MySQL counts milliseconds, MariaDB seconds: set whichever exists.
                $connection->statement('SET SESSION max_execution_time = ' . ($timeout * 1000));
            } catch (PDOException) {
                try {
                    $connection->statement('SET SESSION max_statement_time = ' . $timeout);
                } catch (PDOException) {
                }
            }
        }

        return $this->connection = $connection;
    }

    public function pdo(): PDO
    {
        return $this->connection()->getPdo();
    }

    /** A readable reason for a failed connection. */
    public static function explain(PDOException $e, Database $database): string
    {
        $code = (int) ($e->errorInfo[1] ?? 0);

        return match (true) {
            $code === 1045 => trans('database-manager::strings.errors.access_denied', ['remote' => $database->remote]),
            $code === 2002, $code === 2006, str_contains($e->getMessage(), 'timed out') => trans('database-manager::strings.errors.unreachable'),
            default => $e->getMessage(),
        };
    }

    public static function quoteName(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function quote(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $this->pdo()->quote((string) $value);
    }

    // ---- information -----------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function tables(): array
    {
        $rows = $this->connection()->select(
            'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_ROWS AS rows_estimate,
                    DATA_LENGTH AS data_size, INDEX_LENGTH AS index_size, DATA_FREE AS free_size,
                    AUTO_INCREMENT AS auto_increment, TABLE_COLLATION AS collation, TABLE_COMMENT AS comment,
                    UNIX_TIMESTAMP(CREATE_TIME) AS created, UNIX_TIMESTAMP(UPDATE_TIME) AS updated
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$this->database->database]
        );

        return array_map(fn ($r) => (array) $r, $rows);
    }

    /** @return string[] */
    public function tableNames(bool $includeViews = true): array
    {
        return array_values(array_map(fn ($t) => $t['name'], array_filter($this->tables(), fn ($t) => $includeViews || $t['type'] === 'BASE TABLE')));
    }

    public function hasTable(string $table): bool
    {
        return in_array($table, $this->tableNames(), true);
    }

    /** @return array<int, array<string, mixed>> */
    public function columns(string $table): array
    {
        $rows = $this->connection()->select(
            'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, DATA_TYPE AS data_type, IS_NULLABLE AS nullable,
                    COLUMN_DEFAULT AS default_value, EXTRA AS extra, COLUMN_KEY AS column_key, COLUMN_COMMENT AS comment,
                    CHARACTER_MAXIMUM_LENGTH AS max_length, COLLATION_NAME AS collation, ORDINAL_POSITION AS position
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$this->database->database, $table]
        );

        return array_map(function ($r) {
            $r = (array) $r;
            $r['nullable'] = $r['nullable'] === 'YES';
            // MariaDB quotes literal defaults ('a') and reports no default as the text NULL;
            // MySQL gives the bare literal. Bring both to the MySQL form.
            $default = $r['default_value'];
            if (is_string($default)) {
                if (strtoupper($default) === 'NULL') {
                    $default = null;
                } elseif (strlen($default) >= 2 && $default[0] === "'" && str_ends_with($default, "'")) {
                    $default = str_replace(["''", "\\'"], "'", substr($default, 1, -1));
                }
            }
            $r['default_value'] = $default;

            return $r;
        }, $rows);
    }

    /** @return array<string, array{name: string, unique: bool, type: string, columns: string[]}> */
    public function indexes(string $table): array
    {
        $out = [];
        foreach ($this->connection()->select('SHOW INDEX FROM ' . self::quoteName($table)) as $row) {
            $row = (array) $row;
            $name = $row['Key_name'];
            $out[$name] ??= [
                'name' => $name,
                'unique' => !(int) $row['Non_unique'],
                'type' => $name === 'PRIMARY' ? 'PRIMARY' : ($row['Index_type'] === 'FULLTEXT' ? 'FULLTEXT' : (!(int) $row['Non_unique'] ? 'UNIQUE' : 'INDEX')),
                'columns' => [],
            ];
            $out[$name]['columns'][] = $row['Column_name'] . ($row['Sub_part'] ? '(' . $row['Sub_part'] . ')' : '');
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function foreignKeys(string $table): array
    {
        $rows = $this->connection()->select(
            'SELECT k.CONSTRAINT_NAME AS name, k.COLUMN_NAME AS column_name, k.REFERENCED_TABLE_NAME AS ref_table,
                    k.REFERENCED_COLUMN_NAME AS ref_column, r.UPDATE_RULE AS on_update, r.DELETE_RULE AS on_delete
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = ? AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
            [$this->database->database, $table]
        );

        $out = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $out[$r['name']] ??= ['name' => $r['name'], 'columns' => [], 'ref_table' => $r['ref_table'], 'ref_columns' => [], 'on_update' => $r['on_update'], 'on_delete' => $r['on_delete']];
            $out[$r['name']]['columns'][] = $r['column_name'];
            $out[$r['name']]['ref_columns'][] = $r['ref_column'];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function triggers(): array
    {
        return array_map(fn ($r) => (array) $r, $this->connection()->select(
            'SELECT TRIGGER_NAME AS name, EVENT_MANIPULATION AS event, EVENT_OBJECT_TABLE AS table_name, ACTION_TIMING AS timing, ACTION_STATEMENT AS statement
             FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
            [$this->database->database]
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function routines(): array
    {
        return array_map(fn ($r) => (array) $r, $this->connection()->select(
            'SELECT ROUTINE_NAME AS name, ROUTINE_TYPE AS type, DTD_IDENTIFIER AS returns, CREATED AS created
             FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_NAME',
            [$this->database->database]
        ));
    }

    public function createStatement(string $table): string
    {
        $row = (array) ($this->connection()->select('SHOW CREATE TABLE ' . self::quoteName($table))[0] ?? []);

        return (string) ($row['Create Table'] ?? $row['Create View'] ?? '');
    }

    /** @return array<string, mixed> */
    public function info(): array
    {
        $c = $this->connection();
        $version = (string) ($c->selectOne('SELECT VERSION() AS v')->v ?? '');
        $schema = (array) $c->selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->database->database]);
        $size = (array) $c->selectOne('SELECT COUNT(*) AS tables, COALESCE(SUM(DATA_LENGTH),0) AS data, COALESCE(SUM(INDEX_LENGTH),0) AS idx FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$this->database->database]);

        $grants = [];
        try {
            foreach ($c->select('SHOW GRANTS') as $g) {
                // Never show the password hash MySQL prints in the grant.
                $grants[] = preg_replace("/ IDENTIFIED BY PASSWORD '[^']*'/", '', (string) array_values((array) $g)[0]);
            }
        } catch (PDOException) {
        }

        $processes = [];
        try {
            $processes = array_map(fn ($p) => (array) $p, $c->select('SHOW PROCESSLIST'));
        } catch (PDOException) {
        }

        return [
            'version' => $version,
            'charset' => $schema['charset'] ?? null,
            'collation' => $schema['collation'] ?? null,
            'tables' => (int) ($size['tables'] ?? 0),
            'data_size' => (int) ($size['data'] ?? 0),
            'index_size' => (int) ($size['idx'] ?? 0),
            'grants' => $grants,
            'processes' => $processes,
        ];
    }

    /** @return string[] */
    public function collations(): array
    {
        try {
            return array_map(fn ($r) => $r->Collation, $this->connection()->select("SHOW COLLATION WHERE Charset IN ('utf8mb4','utf8mb3','utf8','latin1','ascii','binary')"));
        } catch (PDOException) {
            return ['utf8mb4_unicode_ci', 'utf8mb4_general_ci', 'utf8mb4_bin'];
        }
    }

    // ---- column helpers ---------------------------------------------------

    public static function isBinary(array $column): bool
    {
        return in_array(strtolower($column['data_type']), ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'geometry', 'point', 'linestring', 'polygon'], true);
    }

    public static function isNumeric(array $column): bool
    {
        return in_array(strtolower($column['data_type']), ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit'], true);
    }

    public static function isLongText(array $column): bool
    {
        return in_array(strtolower($column['data_type']), ['text', 'tinytext', 'mediumtext', 'longtext', 'json'], true);
    }

    /**
     * Columns that identify a row: the primary key, else the first unique index on
     * NOT NULL columns, else null (rows are then matched on every column, LIMIT 1).
     *
     * @return string[]|null
     */
    public function rowKey(string $table, ?array $columns = null): ?array
    {
        $columns ??= $this->columns($table);
        $notNull = array_column(array_filter($columns, fn ($c) => !$c['nullable']), 'name');

        foreach ($this->indexes($table) as $index) {
            if ($index['type'] === 'PRIMARY') {
                return array_map(fn ($c) => preg_replace('/\(\d+\)$/', '', $c), $index['columns']);
            }
        }
        foreach ($this->indexes($table) as $index) {
            $cols = array_map(fn ($c) => preg_replace('/\(\d+\)$/', '', $c), $index['columns']);
            if ($index['unique'] && array_diff($cols, $notNull) === []) {
                return $cols;
            }
        }

        return null;
    }

    /**
     * WHERE clause matching one row from its key values (or every value when there is no key).
     *
     * @param  array<string, mixed>  $values
     */
    public function whereRow(array $values): string
    {
        $parts = [];
        foreach ($values as $column => $value) {
            $parts[] = $value === null ? self::quoteName($column) . ' IS NULL' : self::quoteName($column) . ' = ' . $this->quote($value);
        }

        return implode(' AND ', $parts) ?: '1 = 0';
    }
}
