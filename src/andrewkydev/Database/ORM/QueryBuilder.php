<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

final class QueryBuilder {
    private array $select = [];
    private string $join = '';
    private string $where = '';
    private array $params = [];
    private string $groupBy = '';
    private string $having = '';
    private array $havingParams = [];
    private string $orderBy = '';
    private int $limit = 0;
    private int $offset = 0;
    /** @var string[] */
    private array $withRelations = [];
    /** @var string[] */
    private array $joinFetch = [];
    /** @var array<string, array{alias: string, relation: \andrewkydev\Database\ORM\RelationMapping}> */
    private array $joinFetchMap = [];

    public function __construct(
        private EntityManager $orm,
        private string $className
    ) {
    }

    public function select(string ...$columns): self {
        $this->select = $columns;
        return $this;
    }

    public function join(string $sql): self {
        $this->join = $sql;
        return $this;
    }

    public function where(string|Condition $where, array $params = []): self {
        if ($where instanceof Condition) {
            $this->where = $where->sql;
            $this->params = $where->params;
            return $this;
        }
        $this->where = $where;
        $this->params = $params;
        return $this;
    }

    public function and(Condition $condition): self {
        if ($this->where === '') {
            return $this->where($condition);
        }
        $this->where = '(' . $this->where . ' AND ' . $condition->sql . ')';
        $this->params = array_merge($this->params, $condition->params);
        return $this;
    }

    public function or(Condition $condition): self {
        if ($this->where === '') {
            return $this->where($condition);
        }
        $this->where = '(' . $this->where . ' OR ' . $condition->sql . ')';
        $this->params = array_merge($this->params, $condition->params);
        return $this;
    }

    public function groupBy(string $sql): self {
        $this->groupBy = $sql;
        return $this;
    }

    public function having(string|Condition $having, array $params = []): self {
        if ($having instanceof Condition) {
            $this->having = $having->sql;
            $this->havingParams = $having->params;
            return $this;
        }
        $this->having = $having;
        $this->havingParams = $params;
        return $this;
    }

    public function orderBy(string $sql): self {
        $this->orderBy = $sql;
        return $this;
    }

    public function limit(int $limit, int $offset = 0): self {
        $this->limit = $limit;
        $this->offset = $offset;
        return $this;
    }

    /**
     * @param string[] $relations
     */
    public function withRelations(array $relations): self {
        $this->withRelations = $relations;
        return $this;
    }

    public function withRelation(string $relation): self {
        $this->withRelations[] = $relation;
        return $this;
    }

    /**
     * @param string[] $relations
     */
    public function joinFetch(array $relations): self {
        $this->joinFetch = $relations;
        return $this;
    }

    public function joinFetchRelation(string $relation): self {
        $this->joinFetch[] = $relation;
        return $this;
    }

    public function list(): array {
        [$sql, $map] = $this->buildSelectWithJoins();
        $rows = $this->orm->fetchRows($sql, $this->mergeParams());
        $entities = $this->mapJoinRows($rows, $map);
        $this->orm->cachePutAll($this->className, $entities);
        if ($this->withRelations !== []) {
            $this->orm->loadRelationsFor($entities, $this->withRelations);
        }
        return $entities;
    }

    public function listAsync(callable $onSuccess, ?callable $onError = null): void {
        [$sql, $map] = $this->buildSelectWithJoins();
        $params = $this->mergeParams();
        $this->orm->runSqlAsync($sql, $params, true, function (array $rows) use ($onSuccess, $map): void {
            $entities = $this->mapJoinRows($rows, $map);
            $this->orm->cachePutAll($this->className, $entities);
            if ($this->withRelations !== []) {
                $this->orm->loadRelationsFor($entities, $this->withRelations);
            }
            $onSuccess($entities);
        }, $onError);
    }

    public function one(): ?object {
        [$sql, $map] = $this->buildSelectWithJoins(1);
        $rows = $this->orm->fetchRows($sql, $this->mergeParams());
        if ($rows === []) {
            return null;
        }
        $entities = $this->mapJoinRows([$rows[0]], $map);
        if ($entities === []) {
            return null;
        }
        $entity = $entities[0];
        $this->orm->cachePutAll($this->className, [$entity]);
        if ($this->withRelations !== []) {
            $this->orm->loadRelations($entity, $this->withRelations);
        }
        return $entity;
    }

    public function oneAsync(callable $onSuccess, ?callable $onError = null): void {
        [$sql, $map] = $this->buildSelectWithJoins(1);
        $params = $this->mergeParams();
        $this->orm->runSqlAsync($sql, $params, true, function (array $rows) use ($onSuccess, $map): void {
            if ($rows === []) {
                $onSuccess(null);
                return;
            }
            $entities = $this->mapJoinRows([$rows[0]], $map);
            if ($entities === []) {
                $onSuccess(null);
                return;
            }
            $entity = $entities[0];
            $this->orm->cachePutAll($this->className, [$entity]);
            if ($this->withRelations !== []) {
                $this->orm->loadRelations($entity, $this->withRelations);
            }
            $onSuccess($entity);
        }, $onError);
    }

    public function count(): int {
        $sql = $this->buildCount();
        $rows = $this->orm->fetchRows($sql, $this->mergeParams());
        return (int) ($rows[0]['c'] ?? 0);
    }

    public function countAsync(callable $onSuccess, ?callable $onError = null): void {
        $sql = $this->buildCount();
        $params = $this->mergeParams();
        $this->orm->runSqlAsync($sql, $params, true, function (array $rows) use ($onSuccess): void {
            $onSuccess((int) ($rows[0]['c'] ?? 0));
        }, $onError);
    }

    public function exists(): bool {
        $sql = $this->buildExists();
        $rows = $this->orm->fetchRows($sql, $this->mergeParams());
        return $rows !== [];
    }

    public function existsAsync(callable $onSuccess, ?callable $onError = null): void {
        $sql = $this->buildExists();
        $params = $this->mergeParams();
        $this->orm->runSqlAsync($sql, $params, true, function (array $rows) use ($onSuccess): void {
            $onSuccess($rows !== []);
        }, $onError);
    }

    public function delete(): int {
        if ($this->join !== '' || $this->groupBy !== '' || $this->having !== '') {
            throw new \RuntimeException('delete does not support join/group/having');
        }
        if ($this->where === '') {
            throw new \RuntimeException('delete requires a WHERE clause');
        }
        return $this->orm->deleteWhere($this->className, $this->where, $this->mergeParams());
    }

    public function deleteAsync(callable $onSuccess, ?callable $onError = null): void {
        if ($this->join !== '' || $this->groupBy !== '' || $this->having !== '') {
            throw new \RuntimeException('delete does not support join/group/having');
        }
        if ($this->where === '') {
            throw new \RuntimeException('delete requires a WHERE clause');
        }
        $table = $this->orm->tableFor($this->className);
        $sql = 'DELETE FROM ' . $table . ' WHERE ' . $this->where;
        $params = $this->mergeParams();
        $this->orm->runSqlAsync($sql, $params, false, $onSuccess, $onError);
    }

    private function buildSelect(?int $overrideLimit = null): string {
        $table = $this->orm->tableFor($this->className);
        $select = $this->select === [] ? '*' : implode(', ', $this->select);
        $sql = 'SELECT ' . $select . ' FROM ' . $table;
        if ($this->join !== '') {
            $sql .= ' ' . $this->join;
        }
        if ($this->where !== '') {
            $sql .= ' WHERE ' . $this->where;
        }
        if ($this->groupBy !== '') {
            $sql .= ' GROUP BY ' . $this->groupBy;
        }
        if ($this->having !== '') {
            $sql .= ' HAVING ' . $this->having;
        }
        if ($this->orderBy !== '') {
            $sql .= ' ORDER BY ' . $this->orderBy;
        }
        $limit = $overrideLimit ?? $this->limit;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        if ($this->offset > 0) {
            if ($limit === 0) {
                $sql .= ' LIMIT 2147483647';
            }
            $sql .= ' OFFSET ' . $this->offset;
        }
        return $sql;
    }

    /**
     * @return array{0: string, 1: array<string, array{alias: string, relation: \andrewkydev\Database\ORM\RelationMapping}>}
     */
    private function buildSelectWithJoins(?int $overrideLimit = null): array {
        $meta = $this->orm->metaFor($this->className);
        $baseAlias = 't0';
        $selectParts = [];
        foreach ($meta->fields as $field) {
            $selectParts[] = $baseAlias . '.' . $field->column . ' AS ' . $baseAlias . '__' . $field->column;
        }

        $joins = '';
        $map = [];
        $index = 1;
        foreach ($this->joinFetch as $relationName) {
            $relation = null;
            foreach ($meta->relations as $rel) {
                if ($rel->property->getName() === $relationName) {
                    $relation = $rel;
                    break;
                }
            }
            if ($relation === null) {
                $this->withRelations[] = $relationName;
                continue;
            }
            if (!in_array($relation->type, ['manyToOne', 'oneToOne'], true) || $relation->joinColumn === '') {
                $this->withRelations[] = $relationName;
                continue;
            }
            $alias = 'r' . $index++;
            $targetMeta = $this->orm->metaFor($relation->target);
            foreach ($targetMeta->fields as $field) {
                $selectParts[] = $alias . '.' . $field->column . ' AS ' . $alias . '__' . $field->column;
            }
            $joins .= ' LEFT JOIN ' . $targetMeta->table . ' ' . $alias
                . ' ON ' . $baseAlias . '.' . $relation->joinColumn . ' = ' . $alias . '.' . $relation->referencedColumn;
            $map[$relation->property->getName()] = ['alias' => $alias, 'relation' => $relation];
        }

        $sql = 'SELECT ' . implode(', ', $selectParts) . ' FROM ' . $meta->table . ' ' . $baseAlias;
        $sql .= $joins;
        if ($this->join !== '') {
            $sql .= ' ' . $this->join;
        }
        if ($this->where !== '') {
            $sql .= ' WHERE ' . $this->where;
        }
        if ($this->groupBy !== '') {
            $sql .= ' GROUP BY ' . $this->groupBy;
        }
        if ($this->having !== '') {
            $sql .= ' HAVING ' . $this->having;
        }
        if ($this->orderBy !== '') {
            $sql .= ' ORDER BY ' . $this->orderBy;
        }
        $limit = $overrideLimit ?? $this->limit;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        if ($this->offset > 0) {
            if ($limit === 0) {
                $sql .= ' LIMIT 2147483647';
            }
            $sql .= ' OFFSET ' . $this->offset;
        }
        return [$sql, $map];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, array{alias: string, relation: \andrewkydev\Database\ORM\RelationMapping}> $map
     * @return object[]
     */
    private function mapJoinRows(array $rows, array $map): array {
        $entities = [];
        foreach ($rows as $row) {
            $entity = $this->orm->mapRowWithPrefix($this->className, $row, 't0__');
            if ($entity === null) {
                continue;
            }
            foreach ($map as $name => $info) {
                $relation = $info['relation'];
                $alias = $info['alias'];
                $related = $this->orm->mapRowWithPrefix($relation->target, $row, $alias . '__');
                $relation->property->setValue($entity, $related);
                $this->orm->markRelationLoaded($entity, $name);
                if ($related !== null) {
                    $this->orm->cachePutAll($relation->target, [$related]);
                }
            }
            $entities[] = $entity;
        }
        return $entities;
    }

    private function buildCount(): string {
        $table = $this->orm->tableFor($this->className);
        if ($this->groupBy === '') {
            $sql = 'SELECT COUNT(*) AS c FROM ' . $table;
            if ($this->join !== '') {
                $sql .= ' ' . $this->join;
            }
            if ($this->where !== '') {
                $sql .= ' WHERE ' . $this->where;
            }
            if ($this->having !== '') {
                $sql .= ' HAVING ' . $this->having;
            }
            return $sql;
        }
        $sql = 'SELECT COUNT(*) AS c FROM (SELECT 1 FROM ' . $table;
        if ($this->join !== '') {
            $sql .= ' ' . $this->join;
        }
        if ($this->where !== '') {
            $sql .= ' WHERE ' . $this->where;
        }
        $sql .= ' GROUP BY ' . $this->groupBy;
        if ($this->having !== '') {
            $sql .= ' HAVING ' . $this->having;
        }
        $sql .= ') t';
        return $sql;
    }

    private function buildExists(): string {
        $table = $this->orm->tableFor($this->className);
        $sql = 'SELECT 1 FROM ' . $table;
        if ($this->join !== '') {
            $sql .= ' ' . $this->join;
        }
        if ($this->where !== '') {
            $sql .= ' WHERE ' . $this->where;
        }
        if ($this->groupBy !== '') {
            $sql .= ' GROUP BY ' . $this->groupBy;
        }
        if ($this->having !== '') {
            $sql .= ' HAVING ' . $this->having;
        }
        $sql .= ' LIMIT 1';
        return $sql;
    }

    private function mergeParams(): array {
        return array_merge($this->params, $this->havingParams);
    }
}
