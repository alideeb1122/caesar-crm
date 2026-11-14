<?php

namespace App\Visa;

use RuntimeException;

/**
 * S16 read-only reader of the old-system phpMyAdmin dump. Nothing in the file is executed: only the INSERT value tuples of
 * the four catalog tables are tokenized, with their exact column lists. Other statements and tables are ignored.
 */
final class LegacyCatalogDump
{
    public const COLUMNS = [
        'countries' => ['id', 'name_ar', 'name_en', 'is_active', 'sort_order', 'created_at', 'updated_at'],
        'visa_types' => ['id', 'country_id', 'name_ar', 'name_en', 'is_active', 'sort_order', 'created_at', 'updated_at'],
        'services' => ['id', 'country_id', 'name_ar', 'name_en', 'category', 'is_active', 'sort_order', 'created_at', 'updated_at'],
        'suppliers' => ['id', 'name_ar', 'name_en', 'email', 'phone', 'is_active', 'sort_order', 'created_at', 'updated_at'],
    ];

    /** MariaDB string escapes; any other escaped character stands for itself. */
    private const ESCAPES = ['0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1A", '%' => '\\%', '_' => '\\_'];

    /** @return array<string, array<int, array<string, int|string|null>>> table => source id => row */
    public function parse(string $sql): array
    {
        if (! mb_check_encoding($sql, 'UTF-8')) {
            throw new RuntimeException('The dump is not valid UTF-8.');
        }
        $tables = array_fill_keys(array_keys(self::COLUMNS), null);
        preg_match_all('/^INSERT INTO `([A-Za-z0-9_]+)` \(([^)]*)\) VALUES\s*/m', $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $table = $match[1][0];
            if (! array_key_exists($table, self::COLUMNS)) {
                continue;
            }
            $columns = array_map(fn (string $column): string => trim($column, ' `'), explode(',', $match[2][0]));
            if ($columns !== self::COLUMNS[$table]) {
                throw new RuntimeException("Unexpected columns for {$table}.");
            }
            $tables[$table] ??= [];
            foreach ($this->tuples($sql, $match[0][1] + strlen($match[0][0])) as $values) {
                if (count($values) !== count($columns)) {
                    throw new RuntimeException("Wrong value count in {$table}.");
                }
                $row = array_combine($columns, $values);
                if (! is_int($row['id']) || $row['id'] < 1) {
                    throw new RuntimeException("Invalid id in {$table}.");
                }
                if (isset($tables[$table][$row['id']])) {
                    throw new RuntimeException("Duplicate id {$row['id']} in {$table}.");
                }
                $tables[$table][$row['id']] = $row;
            }
        }
        foreach ($tables as $table => $rows) {
            if ($rows === null) {
                throw new RuntimeException("The dump has no data for {$table}.");
            }
        }

        return $tables;
    }

    private function tuples(string $sql, int $offset): array
    {
        $tuples = [];
        while (true) {
            $offset = $this->expect($sql, $offset, ['(']);
            $values = [];
            do {
                $offset = $this->skipSpace($sql, $offset);
                [$values[], $offset] = $this->value($sql, $offset);
                $offset = $this->expect($sql, $offset, [',', ')']);
            } while ($sql[$offset - 1] === ',');
            $tuples[] = $values;
            $offset = $this->expect($sql, $offset, [',', ';']);
            if ($sql[$offset - 1] === ';') {
                return $tuples;
            }
        }
    }

    private function value(string $sql, int $offset): array
    {
        if (($sql[$offset] ?? '') === "'") {
            return $this->string($sql, $offset + 1);
        }
        if (preg_match('/\G(NULL|-?[0-9]+)(?=\s*[,)])/', $sql, $match, 0, $offset) !== 1) {
            throw new RuntimeException('Unsupported value in the dump.');
        }
        $value = $match[1] === 'NULL' ? null : filter_var($match[1], FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new RuntimeException('Integer out of range in the dump.');
        }

        return [$value, $offset + strlen($match[1])];
    }

    /** Quote and backslash are ASCII, so byte scanning never splits a UTF-8 sequence. */
    private function string(string $sql, int $offset): array
    {
        $value = '';
        $length = strlen($sql);
        while ($offset < $length) {
            $span = strcspn($sql, "\\'", $offset);
            $value .= substr($sql, $offset, $span);
            $offset += $span;
            if ($offset >= $length) {
                break;
            }
            if ($sql[$offset] === '\\') {
                if ($offset + 1 >= $length) {
                    break;
                }
                $value .= self::ESCAPES[$sql[$offset + 1]] ?? $sql[$offset + 1];
                $offset += 2;
            } elseif (($sql[$offset + 1] ?? '') === "'") {
                $value .= "'";
                $offset += 2;
            } else {
                return [$value, $offset + 1];
            }
        }
        throw new RuntimeException('Unterminated string in the dump.');
    }

    private function expect(string $sql, int $offset, array $tokens): int
    {
        $offset = $this->skipSpace($sql, $offset);
        if (! in_array($sql[$offset] ?? '', $tokens, true)) {
            throw new RuntimeException('Malformed INSERT values in the dump.');
        }

        return $offset + 1;
    }

    private function skipSpace(string $sql, int $offset): int
    {
        return $offset + strspn($sql, " \t\r\n", $offset);
    }
}
