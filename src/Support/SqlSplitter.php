<?php

namespace Xolli\DatabaseManager\Support;

/**
 * Splits a SQL script into statements, like the mysql client does: semicolons inside
 * quotes, backticks and comments are ignored, and DELIMITER lines are honoured
 * (needed for triggers and procedures in dumps).
 */
final class SqlSplitter
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        $statements = [];
        $delimiter = ';';
        $buffer = '';
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            // DELIMITER command at the start of a line.
            if (($i === 0 || $sql[$i - 1] === "\n") && trim($buffer) === ''
                && preg_match('/\GDELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/i', $sql, $m, 0, $i)) {
                $delimiter = $m[1];
                $i += strlen($m[0]);
                $buffer = '';
                continue;
            }

            $c = $sql[$i];

            // Quoted strings and identifiers.
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while ($j < $length) {
                    if ($sql[$j] === '\\' && $c !== '`') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $c) {
                        if (($sql[$j + 1] ?? '') === $c) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $buffer .= substr($sql, $i, $j - $i + 1);
                $i = $j + 1;
                continue;
            }

            // Comments: -- , # and /* */ (MySQL /*! ... */ hints are kept).
            if (($c === '-' && substr($sql, $i, 3) === '-- ') || ($c === '-' && substr($sql, $i, 3) === "--\n") || $c === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                $buffer .= "\n";
                continue;
            }
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                if (($sql[$i + 2] ?? '') === '!') {
                    $buffer .= substr($sql, $i, $end - $i);
                }
                $i = $end;
                continue;
            }

            if (substr_compare($sql, $delimiter, $i, strlen($delimiter)) === 0) {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                $i += strlen($delimiter);
                continue;
            }

            $buffer .= $c;
            $i++;
        }

        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /** First keyword of a statement, upper case (SELECT, INSERT, SHOW...). */
    public static function verb(string $statement): string
    {
        $statement = ltrim(preg_replace('/^(\s*\(\s*)+/', '', $statement) ?? $statement);

        return preg_match('/^([A-Za-z]+)/', $statement, $m) ? strtoupper($m[1]) : '';
    }

    public static function returnsRows(string $statement): bool
    {
        return in_array(self::verb($statement), ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'WITH', 'VALUES', 'TABLE', 'CHECKSUM', 'CHECK', 'ANALYZE', 'OPTIMIZE', 'REPAIR', 'CALL', 'HELP'], true);
    }

    public static function isReadOnly(string $statement): bool
    {
        return in_array(self::verb($statement), ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'WITH', 'VALUES', 'TABLE', 'CHECKSUM', 'HELP'], true)
            && !preg_match('/\b(INTO\s+(OUTFILE|DUMPFILE)|FOR\s+UPDATE)\b/i', $statement);
    }
}
