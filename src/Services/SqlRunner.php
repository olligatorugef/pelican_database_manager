<?php

namespace Xolli\DatabaseManager\Services;

use PDO;
use PDOException;
use Throwable;
use Xolli\DatabaseManager\Support\SqlSplitter;

/** Runs SQL scripts statement by statement and collects what each one returned. */
final class SqlRunner
{
    public function __construct(private readonly DbSession $session) {}

    /**
     * @return array{results: list<array<string, mixed>>, executed: int, failed: int, time_ms: float}
     */
    public function run(string $script, bool $readOnly, bool $stopOnError = true, ?int $maxRows = null, int $maxResults = 25): array
    {
        $maxRows ??= (int) config('database-manager.max_result_rows', 1000);
        $statements = SqlSplitter::split($script);
        $results = [];
        $executed = 0;
        $failed = 0;
        $started = microtime(true);
        $pdo = $this->session->pdo();

        foreach ($statements as $statement) {
            if ($readOnly && !SqlSplitter::isReadOnly($statement)) {
                $results[] = ['sql' => $statement, 'type' => 'error', 'error' => trans('database-manager::strings.errors.read_only_statement')];
                $failed++;
                if ($stopOnError) {
                    break;
                }
                continue;
            }

            $t = microtime(true);
            try {
                $result = $this->runOne($pdo, $statement, $maxRows);
                $executed++;
                $result['time_ms'] = round((microtime(true) - $t) * 1000, 1);
                if (count($results) < $maxResults) {
                    $results[] = $result;
                }
            } catch (PDOException $e) {
                $failed++;
                $results[] = ['sql' => $statement, 'type' => 'error', 'error' => self::cleanError($e), 'time_ms' => round((microtime(true) - $t) * 1000, 1)];
                if ($stopOnError) {
                    break;
                }
            }
        }

        if (count($statements) > $maxResults && count($results) >= $maxResults) {
            $results[] = ['sql' => '', 'type' => 'note', 'message' => trans('database-manager::strings.sql.more_results', ['count' => count($statements) - $maxResults])];
        }

        return ['results' => $results, 'executed' => $executed, 'failed' => $failed, 'time_ms' => round((microtime(true) - $started) * 1000, 1), 'total' => count($statements)];
    }

    /** @return array<string, mixed> */
    private function runOne(PDO $pdo, string $statement, int $maxRows): array
    {
        $stmt = $pdo->query($statement);
        $sets = [];

        do {
            if ($stmt->columnCount() > 0) {
                $columns = [];
                for ($i = 0; $i < $stmt->columnCount(); $i++) {
                    $meta = $stmt->getColumnMeta($i) ?: [];
                    $columns[] = (string) ($meta['name'] ?? "col$i");
                }
                $rows = [];
                $truncated = false;
                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    if (count($rows) >= $maxRows) {
                        $truncated = true;
                        break;
                    }
                    $rows[] = array_map(fn ($v) => self::display($v), $row);
                }
                $sets[] = ['columns' => $columns, 'rows' => $rows, 'truncated' => $truncated];
            }
            try {
                $more = $stmt->nextRowset();
            } catch (Throwable) {
                $more = false;
            }
        } while ($more);

        $stmt->closeCursor();

        if ($sets !== []) {
            $first = $sets[0];

            return ['sql' => $statement, 'type' => 'rows', 'columns' => $first['columns'], 'rows' => $first['rows'], 'truncated' => $first['truncated'], 'count' => count($first['rows'])];
        }

        return ['sql' => $statement, 'type' => 'affected', 'affected' => $stmt->rowCount(), 'insert_id' => (string) $pdo->lastInsertId() ?: null];
    }

    /** Text safe for display: binary becomes 0x… (cut), NULL stays null. */
    public static function display(mixed $value, int $limit = 2000): mixed
    {
        if ($value === null || is_int($value) || is_float($value)) {
            return $value;
        }
        $value = (string) $value;
        if (!mb_check_encoding($value, 'UTF-8')) {
            $hex = '0x' . strtoupper(bin2hex(substr($value, 0, 64)));

            return strlen($value) > 64 ? $hex . '… (' . strlen($value) . ' bytes)' : $hex;
        }

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit) . '…' : $value;
    }

    public static function cleanError(PDOException $e): string
    {
        $message = $e->errorInfo[2] ?? $e->getMessage();
        $code = $e->errorInfo[1] ?? null;

        return ($code ? "#$code " : '') . $message;
    }
}
