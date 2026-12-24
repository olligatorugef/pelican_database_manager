<?php

namespace Xolli\DatabaseManager\Services;

use Closure;
use PDO;

/**
 * Writes SQL dumps, CSV and JSON exports chunk by chunk to a callback, so memory stays
 * flat whatever the size of the tables.
 */
final class Dumper
{
    public function __construct(private readonly DbSession $session) {}

    /** PHP 8.4 moved the constant to Pdo\Mysql and deprecates the old one. */
    private static function bufferedAttr(): int
    {
        return defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
    }

    /**
     * @param  string[]  $tables
     * @param  Closure(string): void  $write
     */
    public function sql(array $tables, bool $structure, bool $data, bool $dropFirst, Closure $write, bool $triggers = true): void
    {
        $db = $this->session->database->database;
        $info = $this->session->info();
        $types = array_column($this->session->tables(), 'type', 'name');

        $write("-- Database Manager for Pelican\n-- Database: `$db`\n-- Server version: {$info['version']}\n-- Date: " . now()->toDateTimeString() . "\n\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n\n");

        // Tables first, views after (a view may select from any table).
        usort($tables, fn ($a, $b) => (($types[$a] ?? '') === 'VIEW') <=> (($types[$b] ?? '') === 'VIEW'));

        foreach ($tables as $table) {
            $isView = ($types[$table] ?? '') === 'VIEW';
            $q = DbSession::quoteName($table);

            if ($structure) {
                $write("-- --------------------------------------------------------\n-- " . ($isView ? 'View' : 'Table') . " $q\n\n");
                if ($dropFirst) {
                    $write(($isView ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ') . "$q;\n");
                }
                $create = $this->session->createStatement($table);
                if ($isView) {
                    // Drop the DEFINER: the importing user is rarely the same.
                    $create = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', $create) ?? $create;
                }
                $write($create . ";\n\n");
            }

            if ($data && !$isView) {
                $this->tableData($table, $write);
            }
        }

        if ($structure && $triggers) {
            foreach ($this->session->triggers() as $trigger) {
                if (!in_array($trigger['table_name'], $tables, true)) {
                    continue;
                }
                $row = (array) ($this->session->connection()->select('SHOW CREATE TRIGGER ' . DbSession::quoteName($trigger['name']))[0] ?? []);
                $create = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', (string) ($row['SQL Original Statement'] ?? '')) ?? '';
                if ($create !== '') {
                    $write('DROP TRIGGER IF EXISTS ' . DbSession::quoteName($trigger['name']) . ";\nDELIMITER ;;\n$create;;\nDELIMITER ;\n\n");
                }
            }
        }

        $write("SET FOREIGN_KEY_CHECKS = 1;\n");
    }

    /** @param Closure(string): void $write */
    private function tableData(string $table, Closure $write): void
    {
        $q = DbSession::quoteName($table);
        $columns = $this->session->columns($table);
        $binary = array_map(fn ($c) => DbSession::isBinary($c), $columns);
        $names = implode(', ', array_map(fn ($c) => DbSession::quoteName($c['name']), $columns));
        $pdo = $this->session->pdo();

        $pdo->setAttribute(self::bufferedAttr(), false);
        try {
            $stmt = $pdo->query("SELECT * FROM $q");
            $batch = [];
            $wroteHeader = false;
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $values = [];
                foreach ($row as $i => $value) {
                    $values[] = $value === null ? 'NULL'
                        : ($binary[$i] ? ($value === '' ? "''" : '0x' . bin2hex((string) $value)) : $pdo->quote((string) $value));
                }
                $batch[] = '(' . implode(', ', $values) . ')';
                if (count($batch) >= 200) {
                    if (!$wroteHeader) {
                        $write("-- Data of $q\n");
                        $wroteHeader = true;
                    }
                    $write("INSERT INTO $q ($names) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            $stmt->closeCursor();
            if ($batch !== []) {
                if (!$wroteHeader) {
                    $write("-- Data of $q\n");
                }
                $write("INSERT INTO $q ($names) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            $write("\n");
        } finally {
            $pdo->setAttribute(self::bufferedAttr(), true);
        }
    }

    /** @param Closure(string): void $write */
    public function csv(string $table, string $separator, bool $header, Closure $write): void
    {
        $columns = array_column($this->session->columns($table), 'name');
        $line = fn (array $values) => implode($separator, array_map(function ($v) use ($separator) {
            if ($v === null) {
                return '';
            }
            $v = (string) $v;

            return preg_match('/["\r\n' . preg_quote($separator, '/') . ']/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $values)) . "\r\n";

        if ($header) {
            $write("\xEF\xBB\xBF" . $line($columns));
        }

        $pdo = $this->session->pdo();
        $pdo->setAttribute(self::bufferedAttr(), false);
        try {
            $stmt = $pdo->query('SELECT * FROM ' . DbSession::quoteName($table));
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $write($line($row));
            }
            $stmt->closeCursor();
        } finally {
            $pdo->setAttribute(self::bufferedAttr(), true);
        }
    }

    /** @param Closure(string): void $write */
    public function json(string $table, Closure $write): void
    {
        $pdo = $this->session->pdo();
        $pdo->setAttribute(self::bufferedAttr(), false);
        try {
            $stmt = $pdo->query('SELECT * FROM ' . DbSession::quoteName($table));
            $write("[\n");
            $first = true;
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $row = array_map(fn ($v) => is_string($v) && !mb_check_encoding($v, 'UTF-8') ? base64_encode($v) : $v, $row);
                $write(($first ? '' : ",\n") . json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $first = false;
            }
            $stmt->closeCursor();
            $write("\n]\n");
        } finally {
            $pdo->setAttribute(self::bufferedAttr(), true);
        }
    }
}
