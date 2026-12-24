<?php

namespace Xolli\DatabaseManager\Mcp;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Database;
use App\Models\Server;
use PDOException;
use RuntimeException;
use Xolli\DatabaseManager\Support\Permissions;
use Xolli\DatabaseManager\Services\DbSession;
use Xolli\DatabaseManager\Services\SqlRunner;
use Xolli\DatabaseManager\Support\SqlSplitter;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Mcp\Tools\ToolGroup;

/**
 * SQL tools for the Pelican MCP plugin, added through its documented extension point
 * (ToolRegistry::$groups). Only loaded when that plugin is installed.
 *
 * Same rules as the page: the database's own MySQL user, "view password" to read,
 * "update databases" to change anything.
 */
class DatabaseManagerTools extends ToolGroup
{
    private const SCOPE = 'databases';

    public function tools(): array
    {
        $target = self::serverProp() + ['database' => self::str('Database id or name (from list_databases).')];

        return [
            $this->tool('db_tables', 'List tables', 'List the tables and views of a database with row estimates, size and engine.',
                self::SCOPE, $target, ['server', 'database'],
                fn (array $a, ToolContext $ctx) => $this->tables($a, $ctx), ['readOnly' => true]),

            $this->tool('db_describe', 'Describe table', 'Columns, primary key, indexes, foreign keys and CREATE statement of a table.',
                self::SCOPE, $target + ['table' => self::str('Table name.')], ['server', 'database', 'table'],
                fn (array $a, ToolContext $ctx) => $this->describe($a, $ctx), ['readOnly' => true]),

            $this->tool('db_rows', 'Read rows', 'Read rows of a table, optionally filtered and sorted. Binary values come back as hex.',
                self::SCOPE, $target + [
                    'table' => self::str('Table name.'),
                    'where' => self::str('Optional SQL condition, e.g. "level > 10 AND name LIKE \'a%\'".'),
                    'order_by' => self::str('Optional column to sort on.'),
                    'desc' => self::bool('Sort descending.'),
                    'limit' => self::int('Rows to return, 1-500 (default 50).'),
                    'offset' => self::int('Rows to skip (default 0).'),
                ], ['server', 'database', 'table'],
                fn (array $a, ToolContext $ctx) => $this->rows($a, $ctx), ['readOnly' => true]),

            $this->tool('db_query', 'Run read-only SQL', 'Run reading SQL (SELECT, SHOW, DESCRIBE, EXPLAIN, WITH…). Several statements may be separated by ";". Anything that changes data is refused: use db_execute.',
                self::SCOPE, $target + [
                    'sql' => self::str('SQL to run.'),
                    'max_rows' => self::int('Rows per statement, 1-1000 (default 200).'),
                ], ['server', 'database', 'sql'],
                fn (array $a, ToolContext $ctx) => $this->run($a, $ctx, true), ['readOnly' => true]),

            $this->tool('db_execute', 'Run SQL', 'Run any SQL in the database (INSERT, UPDATE, DELETE, CREATE, ALTER, DROP…), statement by statement, stopping at the first error. Changes cannot be undone: confirm destructive ones with the user first.',
                self::SCOPE, $target + [
                    'sql' => self::str('SQL to run. DELIMITER lines are supported for triggers and procedures.'),
                    'max_rows' => self::int('Rows per statement that returns rows, 1-1000 (default 200).'),
                ], ['server', 'database', 'sql'],
                fn (array $a, ToolContext $ctx) => $this->run($a, $ctx, false), ['destructive' => true]),
        ];
    }

    /** @return array{0: Server, 1: DbSession} */
    private function open(array $a, ToolContext $ctx, bool $write = false, bool $sql = false): array
    {
        $server = $ctx->server($a['server'] ?? '', SubuserPermission::DatabaseRead, false);

        if (!Permissions::canView($ctx->user, $server)) {
            throw new ToolException('Your panel account may not open these databases: it needs "database.read", "database.view-password" and "database-manager.view".');
        }
        if ($sql && !Permissions::canSql($ctx->user, $server)) {
            throw new ToolException('Your panel account may not use the SQL console (missing "database-manager.sql"). Use db_tables, db_describe and db_rows.');
        }
        if ($write && !Permissions::canEdit($ctx->user, $server)) {
            throw new ToolException('Your panel account may only read these databases (missing "database.update" or "database-manager.edit"). Use db_query.');
        }

        $id = trim((string) ($a['database'] ?? ''));
        $database = $server->databases()->with('host')
            ->where(fn ($q) => $q->where('database', $id)->orWhere('id', ctype_digit($id) ? (int) $id : 0))
            ->first();
        if (!$database instanceof Database) {
            throw new ToolException("Database \"$id\" not found on this server. Use list_databases.");
        }

        $session = new DbSession($database);
        try {
            $session->connection();
        } catch (RuntimeException $e) {
            throw new ToolException($e->getMessage());
        }

        return [$server, $session];
    }

    private function table(DbSession $session, mixed $name): string
    {
        $name = (string) $name;
        if (!$session->hasTable($name)) {
            throw new ToolException("Table \"$name\" not found. Tables: " . implode(', ', array_slice($session->tableNames(), 0, 50)));
        }

        return $name;
    }

    private function tables(array $a, ToolContext $ctx): array
    {
        [, $session] = $this->open($a, $ctx);

        return [
            'database' => $session->database->database,
            'tables' => array_map(fn ($t) => array_filter([
                'name' => $t['name'],
                'type' => $t['type'] === 'VIEW' ? 'view' : null,
                'rows' => $t['type'] === 'VIEW' ? null : (int) $t['rows_estimate'],
                'size_kb' => (int) round(((int) $t['data_size'] + (int) $t['index_size']) / 1024),
                'engine' => $t['engine'],
                'comment' => $t['type'] === 'VIEW' ? null : ($t['comment'] ?: null),
            ], fn ($v) => $v !== null), $session->tables()),
        ];
    }

    private function describe(array $a, ToolContext $ctx): array
    {
        [, $session] = $this->open($a, $ctx);
        $table = $this->table($session, $a['table'] ?? '');

        return [
            'table' => $table,
            'columns' => array_map(fn ($c) => array_filter([
                'name' => $c['name'],
                'type' => $c['type'],
                'nullable' => $c['nullable'],
                'default' => $c['default_value'],
                'extra' => $c['extra'] ?: null,
                'comment' => $c['comment'] ?: null,
            ], fn ($v) => $v !== null), $session->columns($table)),
            'primary_key' => $session->rowKey($table),
            'indexes' => array_values($session->indexes($table)),
            'foreign_keys' => array_values($session->foreignKeys($table)),
            'create' => $session->createStatement($table),
        ];
    }

    private function rows(array $a, ToolContext $ctx): array
    {
        [, $session] = $this->open($a, $ctx);
        $table = $this->table($session, $a['table'] ?? '');
        $limit = max(1, min(500, (int) ($a['limit'] ?? 50)));
        $offset = max(0, (int) ($a['offset'] ?? 0));
        $where = trim((string) ($a['where'] ?? ''));

        $sql = 'SELECT * FROM ' . DbSession::quoteName($table);
        if ($where !== '') {
            // The condition goes into a SELECT run as a read-only statement below.
            $sql .= " WHERE ($where)";
        }
        if (!empty($a['order_by'])) {
            if (!in_array($a['order_by'], array_column($session->columns($table), 'name'), true)) {
                throw new ToolException("Unknown column \"{$a['order_by']}\".");
            }
            $sql .= ' ORDER BY ' . DbSession::quoteName($a['order_by']) . (!empty($a['desc']) ? ' DESC' : '');
        }

        $count = 'SELECT COUNT(*) AS n FROM ' . DbSession::quoteName($table) . ($where !== '' ? " WHERE ($where)" : '');
        $report = (new SqlRunner($session))->run("$count;\n$sql LIMIT $limit OFFSET $offset", true, true, $limit);
        $this->failOnError($report);
        [$total, $result] = $report['results'];

        return [
            'total' => (int) ($total['rows'][0][0] ?? 0),
            'offset' => $offset,
            'columns' => $result['columns'],
            'rows' => $result['rows'],
        ];
    }

    private function run(array $a, ToolContext $ctx, bool $readOnly): array
    {
        [$server, $session] = $this->open($a, $ctx, !$readOnly, true);
        $sql = trim((string) ($a['sql'] ?? ''));
        if ($sql === '') {
            throw new ToolException('The "sql" argument is empty.');
        }

        $maxRows = max(1, min(1000, (int) ($a['max_rows'] ?? 200)));
        $report = (new SqlRunner($session))->run($sql, $readOnly, true, $maxRows);

        $changes = array_filter(SqlSplitter::split($sql), fn ($s) => !SqlSplitter::isReadOnly($s));
        if (!$readOnly && $changes && $report['executed'] > 0) {
            Activity::event('server:database-manager.query')
                ->subject($server)
                ->property(['database' => $session->database->database, 'count' => count($changes), 'via' => 'mcp', 'sql' => mb_strimwidth(implode('; ', $changes), 0, 300, '…')])
                ->log();
        }

        // Compact: one entry per statement, without repeating long SQL.
        $results = array_map(function ($r) use ($readOnly) {
            $out = ['sql' => mb_strimwidth(preg_replace('/\s+/', ' ', $r['sql']), 0, 120, '…')];

            return $out + match ($r['type']) {
                'rows' => ['columns' => $r['columns'], 'rows' => $r['rows'], 'truncated' => $r['truncated'] ?: null],
                'affected' => ['affected_rows' => $r['affected'], 'insert_id' => $r['insert_id'] && $r['insert_id'] !== '0' ? $r['insert_id'] : null],
                'error' => ['error' => $readOnly && SqlSplitter::returnsRows($r['sql']) === false && !SqlSplitter::isReadOnly($r['sql'])
                    ? 'db_query only runs reading statements (SELECT, SHOW, EXPLAIN…): use db_execute to change data.'
                    : $r['error']],
                default => ['note' => $r['message'] ?? null],
            };
        }, $report['results']);

        return [
            'executed' => $report['executed'],
            'total' => $report['total'],
            'failed' => $report['failed'],
            'time_ms' => $report['time_ms'],
            'results' => $results,
        ];
    }

    private function failOnError(array $report): void
    {
        foreach ($report['results'] as $r) {
            if ($r['type'] === 'error') {
                throw new ToolException($r['error']);
            }
        }
    }
}
