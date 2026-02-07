<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

final class Conditions {
    /**
     * @param array<int, mixed> $params
     */
    public static function raw(string $sql, array $params = []): Condition {
        return new Condition($sql, $params);
    }

    public static function eq(string $column, mixed $value): Condition {
        return new Condition($column . ' = ?', [$value]);
    }

    public static function ne(string $column, mixed $value): Condition {
        return new Condition($column . ' <> ?', [$value]);
    }

    public static function gt(string $column, mixed $value): Condition {
        return new Condition($column . ' > ?', [$value]);
    }

    public static function gte(string $column, mixed $value): Condition {
        return new Condition($column . ' >= ?', [$value]);
    }

    public static function lt(string $column, mixed $value): Condition {
        return new Condition($column . ' < ?', [$value]);
    }

    public static function lte(string $column, mixed $value): Condition {
        return new Condition($column . ' <= ?', [$value]);
    }

    public static function like(string $column, mixed $value): Condition {
        return new Condition($column . ' LIKE ?', [$value]);
    }

    /**
     * @param array<int, mixed> $values
     */
    public static function in(string $column, array $values): Condition {
        if ($values === []) {
            return new Condition('1=0', []);
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        return new Condition($column . ' IN (' . $placeholders . ')', array_values($values));
    }

    public static function isNull(string $column): Condition {
        return new Condition($column . ' IS NULL');
    }

    public static function isNotNull(string $column): Condition {
        return new Condition($column . ' IS NOT NULL');
    }
}
