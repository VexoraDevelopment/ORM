<?php

declare(strict_types=1);

namespace andrewkydev\Database\Schema;

use andrewkydev\Database\Config\DatabaseConfig;
use andrewkydev\Database\Connection\ConnectionManager;

final class SchemaManager {
    public function __construct(
        private ConnectionManager $connections,
        private DatabaseConfig $config
    ) {
    }

    public function createDatabase(string $name): void {
        $this->execute('CREATE DATABASE ' . $name);
    }

    public function dropDatabase(string $name): void {
        $this->execute('DROP DATABASE ' . $name);
    }

    public function createTable(TableSpec $spec): void {
        $columns = [];
        foreach ($spec->columns as $column) {
            $columns[] = $this->columnDefinition($column);
        }
        $primary = $spec->primaryKey;
        if ($primary === []) {
            foreach ($spec->columns as $column) {
                if ($column->primaryKey) {
                    $primary[] = $column->name;
                }
            }
        }
        if ($primary !== []) {
            $columns[] = 'PRIMARY KEY (' . implode(', ', $primary) . ')';
        }
        $sql = 'CREATE TABLE ' . $spec->name . ' (' . implode(', ', $columns) . ')';
        $this->execute($sql);

        foreach ($spec->indexes as $index) {
            $this->addIndex($spec->name, $index);
        }
    }

    public function dropTable(string $table): void {
        $this->execute('DROP TABLE ' . $table);
    }

    public function addColumn(string $table, ColumnSpec $column): void {
        $this->execute('ALTER TABLE ' . $table . ' ADD COLUMN ' . $this->columnDefinition($column));
    }

    public function updateColumn(string $table, ColumnSpec $column): void {
        if ($this->config->driver === SqlDialect::MYSQL) {
            $this->execute('ALTER TABLE ' . $table . ' MODIFY COLUMN ' . $this->columnDefinition($column));
            return;
        }
        $name = $column->name;
        $this->execute('ALTER TABLE ' . $table . ' ALTER COLUMN ' . $name . ' TYPE ' . $this->resolveColumnType($column));
        if ($column->nullable) {
            $this->execute('ALTER TABLE ' . $table . ' ALTER COLUMN ' . $name . ' DROP NOT NULL');
        } else {
            $this->execute('ALTER TABLE ' . $table . ' ALTER COLUMN ' . $name . ' SET NOT NULL');
        }
        if ($column->default === null || $column->default === '') {
            $this->execute('ALTER TABLE ' . $table . ' ALTER COLUMN ' . $name . ' DROP DEFAULT');
        } else {
            $this->execute('ALTER TABLE ' . $table . ' ALTER COLUMN ' . $name . ' SET DEFAULT ' . $column->default);
        }
    }

    public function dropColumn(string $table, string $column): void {
        $this->execute('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
    }

    public function addIndex(string $table, IndexSpec $index): void {
        $prefix = $index->unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ';
        $this->execute($prefix . $index->name . ' ON ' . $table . ' (' . implode(', ', $index->columns) . ')');
    }

    public function dropIndex(string $table, string $indexName): void {
        if ($this->config->driver === SqlDialect::POSTGRES) {
            $this->execute('DROP INDEX ' . $indexName);
            return;
        }
        $this->execute('DROP INDEX ' . $indexName . ' ON ' . $table);
    }

    private function execute(string $sql): void {
        $stmt = $this->connections->getConnection()->prepare($sql);
        $stmt->execute();
    }

    private function columnDefinition(ColumnSpec $column): string {
        $sql = $column->name . ' ' . $this->resolveColumnType($column);
        if (!$column->nullable) {
            $sql .= ' NOT NULL';
        }
        if ($column->default !== null && $column->default !== '') {
            $sql .= ' DEFAULT ' . $column->default;
        }
        if ($column->autoIncrement && $this->config->driver === SqlDialect::MYSQL) {
            $sql .= ' AUTO_INCREMENT';
        }
        return $sql;
    }

    private function resolveColumnType(ColumnSpec $column): string {
        if (!$column->autoIncrement || $this->config->driver !== SqlDialect::POSTGRES) {
            return $column->type;
        }
        $type = strtoupper($column->type);
        if (str_contains($type, 'BIG')) {
            return 'BIGSERIAL';
        }
        if (str_contains($type, 'INT')) {
            return 'SERIAL';
        }
        return $column->type;
    }
}
