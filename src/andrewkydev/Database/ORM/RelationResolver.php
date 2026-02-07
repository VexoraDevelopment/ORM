<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

final class RelationResolver {
    public function __construct(private EntityManager $orm) {
    }

    public function load(object $entity, RelationMapping $relation): void {
        $value = match ($relation->type) {
            'oneToOne' => $this->loadOneToOne($entity, $relation),
            'manyToOne' => $this->loadManyToOne($entity, $relation),
            'oneToMany' => $this->loadOneToMany($entity, $relation),
            'manyToMany' => $this->loadManyToMany($entity, $relation),
            default => null,
        };
        $relation->property->setValue($entity, $value);
    }

    private function loadOneToOne(object $entity, RelationMapping $relation): ?object {
        if ($relation->mappedBy !== '') {
            $targetMeta = $this->orm->metaFor($relation->target);
            $sourceMeta = $this->orm->metaFor(get_class($entity));
            if ($sourceMeta->idField === null) {
                return null;
            }
            $idValue = $sourceMeta->idField->property->getValue($entity);
            $rows = $this->orm->fetchRows(
                'SELECT * FROM ' . $targetMeta->table . ' WHERE ' . $relation->mappedBy . ' = ? LIMIT 1',
                [$idValue]
            );
            if ($rows === []) {
                return null;
            }
            return $this->orm->mapRowsFor($relation->target, [$rows[0]])[0];
        }
        if ($relation->joinColumn === '') {
            return null;
        }
        $joinValue = $this->orm->valueByColumn($entity, $relation->joinColumn);
        if ($joinValue === null) {
            return null;
        }
        return $this->orm->findOneWhere($relation->target, $relation->referencedColumn . ' = ?', [$joinValue]);
    }

    private function loadManyToOne(object $entity, RelationMapping $relation): ?object {
        if ($relation->joinColumn === '') {
            return null;
        }
        $joinValue = $this->orm->valueByColumn($entity, $relation->joinColumn);
        if ($joinValue === null) {
            return null;
        }
        return $this->orm->findOneWhere($relation->target, $relation->referencedColumn . ' = ?', [$joinValue]);
    }

    private function loadOneToMany(object $entity, RelationMapping $relation): array {
        $sourceMeta = $this->orm->metaFor(get_class($entity));
        if ($sourceMeta->idField === null) {
            return [];
        }
        $idValue = $sourceMeta->idField->property->getValue($entity);
        return $this->orm->findWhere($relation->target, $relation->mappedBy . ' = ?', [$idValue]);
    }

    private function loadManyToMany(object $entity, RelationMapping $relation): array {
        $sourceMeta = $this->orm->metaFor(get_class($entity));
        if ($sourceMeta->idField === null) {
            return [];
        }
        $idValue = $sourceMeta->idField->property->getValue($entity);
        $rows = $this->orm->fetchRows(
            'SELECT ' . $relation->inverseJoinColumn . ' FROM ' . $relation->joinTable . ' WHERE ' . $relation->joinColumn . ' = ?',
            [$idValue]
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn(array $row): mixed => $row[$relation->inverseJoinColumn], $rows);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $targetMeta = $this->orm->metaFor($relation->target);
        $targetIdColumn = $targetMeta->idField?->column ?? 'id';
        $targetRows = $this->orm->fetchRows(
            'SELECT * FROM ' . $targetMeta->table . ' WHERE ' . $targetIdColumn . ' IN (' . $placeholders . ')',
            $ids
        );
        return $this->orm->mapRowsFor($relation->target, $targetRows);
    }
}
