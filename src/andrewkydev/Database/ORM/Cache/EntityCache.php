<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Cache;

use andrewkydev\Database\ORM\EntityMetadata;
use ReflectionProperty;

final class EntityCache {
    /** @var array<string, array<string, array{entity: object, ts: int}>> */
    private array $byColumn = [];
    /** @var array<string, ReflectionProperty> */
    private array $columnToProperty = [];

    /**
     * @param string[] $keyColumns
     */
    public function __construct(
        private readonly string         $className,
        private readonly EntityMetadata $meta,
        private readonly array          $keyColumns,
        private readonly int            $ttlSeconds,
        private readonly int $maxEntries
    ) {
        foreach ($meta->fields as $field) {
            $this->columnToProperty[$field->column] = $field->property;
        }
        foreach ($keyColumns as $column) {
            $this->byColumn[$column] = [];
        }
    }

    public function className(): string {
        return $this->className;
    }

    /**
     * @return string[]
     */
    public function keyColumns(): array {
        return $this->keyColumns;
    }

    public function get(string $column, mixed $value): ?object {
        if (!isset($this->byColumn[$column])) {
            return null;
        }
        $key = $this->key($value);
        if (!isset($this->byColumn[$column][$key])) {
            return null;
        }
        $entry = $this->byColumn[$column][$key];
        if ($this->ttlSeconds > 0 && (time() - $entry['ts']) > $this->ttlSeconds) {
            unset($this->byColumn[$column][$key]);
            return null;
        }
        return $entry['entity'];
    }

    public function put(object $entity): void {
        foreach ($this->keyColumns as $column) {
            $prop = $this->columnToProperty[$column] ?? null;
            if ($prop === null) {
                continue;
            }
            $value = $prop->getValue($entity);
            if ($value === null) {
                continue;
            }
            $this->byColumn[$column][$this->key($value)] = [
                'entity' => $entity,
                'ts' => time(),
            ];
            $this->evictIfNeeded($column);
        }
    }

    public function remove(object $entity): void {
        foreach ($this->keyColumns as $column) {
            $prop = $this->columnToProperty[$column] ?? null;
            if ($prop === null) {
                continue;
            }
            $value = $prop->getValue($entity);
            if ($value === null) {
                continue;
            }
            $key = $this->key($value);
            unset($this->byColumn[$column][$key]);
        }
    }

    private function evictIfNeeded(string $column): void {
        if ($this->maxEntries <= 0) {
            return;
        }
        if (!isset($this->byColumn[$column])) {
            return;
        }
        $entries = $this->byColumn[$column];
        if (count($entries) <= $this->maxEntries) {
            return;
        }
        $oldestKey = null;
        $oldestTs = PHP_INT_MAX;
        foreach ($entries as $key => $entry) {
            if ($entry['ts'] < $oldestTs) {
                $oldestTs = $entry['ts'];
                $oldestKey = $key;
            }
        }
        if ($oldestKey !== null) {
            unset($this->byColumn[$column][$oldestKey]);
        }
    }

    private function key(mixed $value): string {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return (string) $value;
    }
}
