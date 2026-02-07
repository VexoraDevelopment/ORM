<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

use andrewkydev\Database\Config\DatabaseConfig;
use andrewkydev\Database\Connection\ConnectionManager;
use andrewkydev\Database\ORM\Cache\CacheManager;
use andrewkydev\Database\Query\SqlTask;
use pocketmine\Server;

final class EntityManager {
    /** @var array<string, EntityMetadata> */
    private array $metadata = [];
    /** @var array<string, TypeAdapter> */
    private array $adapters = [];
    private CacheManager $cache;
    private \WeakMap $loadedRelations;

    public function __construct(
        private ConnectionManager $connections,
        private DatabaseConfig $config
    ) {
        $this->cache = new CacheManager($config);
        $this->loadedRelations = new \WeakMap();
    }

    public function cache(): CacheManager {
        return $this->cache;
    }

    /**
     * @param string[] $keyColumns
     */
    public function enableCache(string $className, array $keyColumns = [], bool $preload = false): void {
        if (!$this->cache->enabled()) {
            return;
        }
        $meta = $this->meta($className);
        $this->cache->register($className, $meta, $keyColumns, $preload, $this);
    }

    public function registerAdapter(string $className, TypeAdapter $adapter): void {
        $this->adapters[$className] = $adapter;
    }

    public function insert(object $entity): void {
        $this->cascadePersist($entity, true);
        $meta = $this->meta(get_class($entity));
        $columns = [];
        $values = [];
        foreach ($meta->fields as $field) {
            $value = $field->property->getValue($entity);
            if ($field->isId && $field->autoIncrement && !$this->hasValue($value)) {
                continue;
            }
            $columns[] = $field->column;
            $values[] = $this->toDatabaseValue($field, $value);
        }

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO ' . $meta->table . ' (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')';
        $stmt = $this->connections->getConnection()->prepare($sql);
        $stmt->execute($values);

        if ($meta->idField !== null && $meta->idField->autoIncrement) {
            $id = $this->connections->getConnection()->lastInsertId();
            if ($id !== false && $id !== '') {
                $meta->idField->property->setValue($entity, $this->castValue($meta->idField->property, $id));
            }
        }

        if ($this->cache->enabled()) {
            $this->cache->put(get_class($entity), $entity);
        }

        $this->cascadePersistAfter($entity);
    }

    public function update(object $entity): void {
        $this->cascadePersist($entity, false);
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        $idValue = $meta->idField->property->getValue($entity);
        if (!$this->hasValue($idValue)) {
            throw new \RuntimeException('Entity id is required for update');
        }
        $sets = [];
        $values = [];
        foreach ($meta->fields as $field) {
            if ($field->isId) {
                continue;
            }
            $sets[] = $field->column . ' = ?';
            $values[] = $this->toDatabaseValue($field, $field->property->getValue($entity));
        }
        $values[] = $idValue;
        $sql = 'UPDATE ' . $meta->table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $meta->idField->column . ' = ?';
        if ($this->cache->enabled() && $this->cache->writeBehind()) {
            $this->cache->put(get_class($entity), $entity);
            $this->cache->queueUpdate(get_class($entity), $entity, $this);
            return;
        }

        $this->executeUpdate($sql, $values);

        if ($this->cache->enabled()) {
            $this->cache->put(get_class($entity), $entity);
        }

        $this->cascadePersistAfter($entity);
    }

    public function delete(object $entity): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        $idValue = $meta->idField->property->getValue($entity);
        if (!$this->hasValue($idValue)) {
            throw new \RuntimeException('Entity id is required for delete');
        }
        $sql = 'DELETE FROM ' . $meta->table . ' WHERE ' . $meta->idField->column . ' = ?';
        if ($this->cache->enabled() && $this->cache->writeBehind()) {
            $this->cache->remove(get_class($entity), $entity);
            $this->cache->queueDelete(get_class($entity), $entity, $this);
            return;
        }

        $this->executeUpdate($sql, [$idValue]);

        if ($this->cache->enabled()) {
            $this->cache->remove(get_class($entity), $entity);
        }

        $this->cascadeRemove($entity);
    }

    public function findById(string $className, mixed $id): ?object {
        $meta = $this->meta($className);
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        if ($this->cache->enabled()) {
            $cached = $this->cache->get($className, $meta->idField->column, $id);
            if ($cached !== null) {
                return $cached;
            }
        }
        $rows = $this->queryRows(
            'SELECT * FROM ' . $meta->table . ' WHERE ' . $meta->idField->column . ' = ?',
            [$id]
        );
        if ($rows === []) {
            return null;
        }
        $entity = $this->mapRow($className, $rows[0]);
        if ($this->cache->enabled()) {
            $this->cache->put($className, $entity);
        }
        return $entity;
    }

    public function findAll(string $className): array {
        $meta = $this->meta($className);
        $rows = $this->queryRows('SELECT * FROM ' . $meta->table, []);
        return $this->mapRows($className, $rows);
    }

    public function findOneWhere(string $className, string $where, array $params = []): ?object {
        if ($this->cache->enabled() && count($params) === 1) {
            $column = $this->parseEqualityColumn($where);
            if ($column !== null) {
                $cached = $this->cache->get($className, $column, $params[0]);
                if ($cached !== null) {
                    return $cached;
                }
            }
        }
        $rows = $this->findWhere($className, $where, $params, '', 1, 0);
        $entity = $rows[0] ?? null;
        if ($entity !== null && $this->cache->enabled()) {
            $this->cache->put($className, $entity);
        }
        return $entity;
    }

    public function findWhere(
        string $className,
        string $where,
        array $params = [],
        string $orderBy = '',
        int $limit = 0,
        int $offset = 0
    ): array {
        $meta = $this->meta($className);
        $sql = 'SELECT * FROM ' . $meta->table;
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }
        if ($orderBy !== '') {
            $sql .= ' ORDER BY ' . $orderBy;
        }
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        if ($offset > 0) {
            if ($limit === 0) {
                $sql .= ' LIMIT 2147483647';
            }
            $sql .= ' OFFSET ' . $offset;
        }
        $rows = $this->queryRows($sql, $params);
        $entities = $this->mapRows($className, $rows);
        if ($this->cache->enabled()) {
            foreach ($entities as $entity) {
                $this->cache->put($className, $entity);
            }
        }
        return $entities;
    }

    public function count(string $className, string $where = '', array $params = []): int {
        $meta = $this->meta($className);
        $sql = 'SELECT COUNT(*) AS c FROM ' . $meta->table;
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }
        $rows = $this->queryRows($sql, $params);
        return (int) ($rows[0]['c'] ?? 0);
    }

    public function exists(string $className, string $where, array $params = []): bool {
        $meta = $this->meta($className);
        $sql = 'SELECT 1 FROM ' . $meta->table . ' WHERE ' . $where . ' LIMIT 1';
        $rows = $this->queryRows($sql, $params);
        return $rows !== [];
    }

    public function deleteWhere(string $className, string $where, array $params = []): int {
        if ($where === '') {
            throw new \RuntimeException('deleteWhere requires a WHERE clause');
        }
        $meta = $this->meta($className);
        $sql = 'DELETE FROM ' . $meta->table . ' WHERE ' . $where;
        return $this->executeUpdate($sql, $params);
    }

    public function query(string $className): QueryBuilder {
        return new QueryBuilder($this, $className);
    }

    public function insertAsync(object $entity, callable $onSuccess, ?callable $onError = null): void {
        $meta = $this->meta(get_class($entity));
        $columns = [];
        $values = [];
        foreach ($meta->fields as $field) {
            $value = $field->property->getValue($entity);
            if ($field->isId && $field->autoIncrement && !$this->hasValue($value)) {
                continue;
            }
            $columns[] = $field->column;
            $values[] = $this->toDatabaseValue($field, $value);
        }
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO ' . $meta->table . ' (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')';
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $values, false);
        $task->onResult(function (int $rows) use ($entity, $onSuccess): void {
            if ($this->cache->enabled()) {
                $this->cache->put(get_class($entity), $entity);
            }
            $onSuccess($rows);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function updateAsync(object $entity, callable $onSuccess, ?callable $onError = null): void {
        if ($this->cache->enabled() && $this->cache->writeBehind()) {
            $this->cache->put(get_class($entity), $entity);
            $this->cache->queueUpdate(get_class($entity), $entity, $this);
            $onSuccess(1);
            return;
        }
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        $idValue = $meta->idField->property->getValue($entity);
        if (!$this->hasValue($idValue)) {
            throw new \RuntimeException('Entity id is required for update');
        }
        $sets = [];
        $values = [];
        foreach ($meta->fields as $field) {
            if ($field->isId) {
                continue;
            }
            $sets[] = $field->column . ' = ?';
            $values[] = $this->toDatabaseValue($field, $field->property->getValue($entity));
        }
        $values[] = $idValue;
        $sql = 'UPDATE ' . $meta->table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $meta->idField->column . ' = ?';
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $values, false);
        $task->onResult(function (int $rows) use ($entity, $onSuccess): void {
            if ($this->cache->enabled()) {
                $this->cache->put(get_class($entity), $entity);
            }
            $onSuccess($rows);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function deleteAsync(object $entity, callable $onSuccess, ?callable $onError = null): void {
        if ($this->cache->enabled() && $this->cache->writeBehind()) {
            $this->cache->remove(get_class($entity), $entity);
            $this->cache->queueDelete(get_class($entity), $entity, $this);
            $onSuccess(1);
            return;
        }
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        $idValue = $meta->idField->property->getValue($entity);
        if (!$this->hasValue($idValue)) {
            throw new \RuntimeException('Entity id is required for delete');
        }
        $sql = 'DELETE FROM ' . $meta->table . ' WHERE ' . $meta->idField->column . ' = ?';
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, [$idValue], false);
        $task->onResult(function (int $rows) use ($entity, $onSuccess): void {
            if ($this->cache->enabled()) {
                $this->cache->remove(get_class($entity), $entity);
            }
            $onSuccess($rows);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function findByIdAsync(string $className, mixed $id, callable $onSuccess, ?callable $onError = null): void {
        $meta = $this->meta($className);
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        if ($this->cache->enabled()) {
            $cached = $this->cache->get($className, $meta->idField->column, $id);
            if ($cached !== null) {
                $onSuccess($cached);
                return;
            }
        }
        $sql = 'SELECT * FROM ' . $meta->table . ' WHERE ' . $meta->idField->column . ' = ?';
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, [$id], true);
        $task->onResult(function (array $rows) use ($className, $onSuccess): void {
            if ($rows === []) {
                $onSuccess(null);
                return;
            }
            $entity = $this->mapRow($className, $rows[0]);
            if ($this->cache->enabled()) {
                $this->cache->put($className, $entity);
            }
            $onSuccess($entity);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function findWhereAsync(
        string $className,
        string $where,
        array $params,
        string $orderBy,
        int $limit,
        int $offset,
        callable $onSuccess,
        ?callable $onError = null
    ): void {
        $meta = $this->meta($className);
        $sql = 'SELECT * FROM ' . $meta->table;
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }
        if ($orderBy !== '') {
            $sql .= ' ORDER BY ' . $orderBy;
        }
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        if ($offset > 0) {
            if ($limit === 0) {
                $sql .= ' LIMIT 2147483647';
            }
            $sql .= ' OFFSET ' . $offset;
        }
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $params, true);
        $task->onResult(function (array $rows) use ($className, $onSuccess): void {
            $entities = $this->mapRows($className, $rows);
            if ($this->cache->enabled()) {
                foreach ($entities as $entity) {
                    $this->cache->put($className, $entity);
                }
            }
            $onSuccess($entities);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function findOneWhereAsync(string $className, string $where, array $params, callable $onSuccess, ?callable $onError = null): void {
        if ($this->cache->enabled() && count($params) === 1) {
            $column = $this->parseEqualityColumn($where);
            if ($column !== null) {
                $cached = $this->cache->get($className, $column, $params[0]);
                if ($cached !== null) {
                    $onSuccess($cached);
                    return;
                }
            }
        }
        $this->findWhereAsync($className, $where, $params, '', 1, 0, function (array $rows) use ($onSuccess, $className): void {
            $entity = $rows[0] ?? null;
            if ($entity !== null && $this->cache->enabled()) {
                $this->cache->put($className, $entity);
            }
            $onSuccess($entity);
        }, $onError);
    }

    public function countAsync(string $className, string $where, array $params, callable $onSuccess, ?callable $onError = null): void {
        $meta = $this->meta($className);
        $sql = 'SELECT COUNT(*) AS c FROM ' . $meta->table;
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $params, true);
        $task->onResult(function (array $rows) use ($onSuccess): void {
            $onSuccess((int) ($rows[0]['c'] ?? 0));
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function existsAsync(string $className, string $where, array $params, callable $onSuccess, ?callable $onError = null): void {
        $meta = $this->meta($className);
        $sql = 'SELECT 1 FROM ' . $meta->table . ' WHERE ' . $where . ' LIMIT 1';
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $params, true);
        $task->onResult(function (array $rows) use ($onSuccess): void {
            $onSuccess($rows !== []);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function deleteWhereAsync(string $className, string $where, array $params, callable $onSuccess, ?callable $onError = null): void {
        if ($where === '') {
            throw new \RuntimeException('deleteWhere requires a WHERE clause');
        }
        $meta = $this->meta($className);
        $sql = 'DELETE FROM ' . $meta->table . ' WHERE ' . $where;
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $params, false);
        $task->onResult($onSuccess, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function findAllAsync(string $className, callable $onSuccess, ?callable $onError = null): void {
        $meta = $this->meta($className);
        $sql = 'SELECT * FROM ' . $meta->table;
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, [], true);
        $task->onResult(function (array $rows) use ($className, $onSuccess): void {
            $entities = $this->mapRows($className, $rows);
            if ($this->cache->enabled()) {
                foreach ($entities as $entity) {
                    $this->cache->put($className, $entity);
                }
            }
            $onSuccess($entities);
        }, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function updateDirect(object $entity): void {
        $this->updateDirectInternal($entity);
    }

    public function deleteDirect(object $entity): void {
        $this->deleteDirectInternal($entity);
    }

    public function tableFor(string $className): string {
        return $this->meta($className)->table;
    }

    public function fetchRows(string $sql, array $params): array {
        return $this->queryRows($sql, $params);
    }

    public function mapRowsFor(string $className, array $rows): array {
        return $this->mapRows($className, $rows);
    }

    public function cachePutAll(string $className, array $entities): void {
        if (!$this->cache->enabled()) {
            return;
        }
        foreach ($entities as $entity) {
            $this->cache->put($className, $entity);
        }
    }

    public function runSqlAsync(string $sql, array $params, bool $fetchAll, callable $onSuccess, ?callable $onError = null): void {
        $task = new SqlTask($this->dsn(), $this->config->username, $this->config->password, $sql, $params, $fetchAll);
        $task->onResult($onSuccess, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function metaFor(string $className): EntityMetadata {
        return $this->meta($className);
    }

    public function loadRelations(object $entity, array $fields = []): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->relations === []) {
            return;
        }
        $resolver = new RelationResolver($this);
        foreach ($meta->relations as $relation) {
            if ($fields !== [] && !in_array($relation->property->getName(), $fields, true)) {
                continue;
            }
            if ($this->isRelationLoaded($entity, $relation->property->getName())) {
                continue;
            }
            $resolver->load($entity, $relation);
            $this->markRelationLoaded($entity, $relation->property->getName());
        }
    }

    public function loadRelation(object $entity, string $field): void {
        $this->loadRelations($entity, [$field]);
    }

    /**
     * @param object[] $entities
     * @param string[] $fields
     */
    public function loadRelationsFor(array $entities, array $fields = []): void {
        if ($entities === []) {
            return;
        }
        $groups = [];
        foreach ($entities as $entity) {
            $groups[get_class($entity)][] = $entity;
        }
        foreach ($groups as $className => $items) {
            $meta = $this->meta($className);
            if ($meta->relations === []) {
                continue;
            }
            foreach ($meta->relations as $relation) {
                if ($fields !== [] && !in_array($relation->property->getName(), $fields, true)) {
                    continue;
                }
                $this->batchLoadRelation($items, $meta, $relation);
            }
        }
    }

    public function valueByColumn(object $entity, string $column): mixed {
        $meta = $this->meta(get_class($entity));
        foreach ($meta->fields as $field) {
            if ($field->column === $column) {
                return $field->property->getValue($entity);
            }
        }
        return null;
    }

    public function markRelationLoaded(object $entity, string $field): void {
        $loaded = $this->loadedRelations[$entity] ?? [];
        $loaded[$field] = true;
        $this->loadedRelations[$entity] = $loaded;
    }

    private function isRelationLoaded(object $entity, string $field): bool {
        $loaded = $this->loadedRelations[$entity] ?? [];
        return isset($loaded[$field]);
    }

    public function save(object $entity): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            $this->insert($entity);
            return;
        }
        $idValue = $meta->idField->property->getValue($entity);
        if ($this->hasValue($idValue)) {
            $this->update($entity);
        } else {
            $this->insert($entity);
        }
    }

    private function cascadePersist(object $entity, bool $beforeInsert): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->relations === []) {
            return;
        }
        foreach ($meta->relations as $relation) {
            if (!$relation->cascadePersist) {
                continue;
            }
            if (in_array($relation->type, ['manyToOne', 'oneToOne'], true) && $relation->joinColumn !== '') {
                $target = $relation->property->getValue($entity);
                if ($target === null) {
                    continue;
                }
                $this->save($target);
                $targetId = $this->extractIdValue($target, $relation->referencedColumn);
                if ($targetId !== null) {
                    $this->setValueByColumn($entity, $relation->joinColumn, $targetId);
                }
            } elseif ($relation->type === 'oneToMany' && $beforeInsert) {
                // Defer to after insert/update to have parent id
                continue;
            } elseif ($relation->type === 'manyToMany' && $beforeInsert) {
                // Defer to after insert/update to have parent id
                continue;
            }
        }
    }

    private function cascadePersistAfter(object $entity): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->relations === []) {
            return;
        }
        foreach ($meta->relations as $relation) {
            if (!$relation->cascadePersist) {
                continue;
            }
            if ($relation->type === 'oneToMany') {
                $items = $relation->property->getValue($entity);
                if (!is_array($items)) {
                    continue;
                }
                $idValue = $this->extractIdValue($entity, 'id');
                if ($idValue === null) {
                    continue;
                }
                foreach ($items as $child) {
                    if (!is_object($child)) {
                        continue;
                    }
                    $this->setValueByColumn($child, $relation->mappedBy, $idValue);
                    $this->save($child);
                }
            } elseif ($relation->type === 'manyToMany') {
                $items = $relation->property->getValue($entity);
                if (!is_array($items)) {
                    continue;
                }
                $ownerId = $this->extractIdValue($entity, 'id');
                if ($ownerId === null) {
                    continue;
                }
                $this->syncJoinTable($relation, $ownerId, $items);
            }
        }
    }

    private function cascadeRemove(object $entity): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->relations === []) {
            return;
        }
        foreach ($meta->relations as $relation) {
            if (!$relation->cascadeRemove) {
                continue;
            }
            if (in_array($relation->type, ['manyToOne', 'oneToOne'], true)) {
                $target = $relation->property->getValue($entity);
                if (is_object($target)) {
                    $this->delete($target);
                }
            } elseif ($relation->type === 'oneToMany') {
                $idValue = $this->extractIdValue($entity, 'id');
                if ($idValue === null) {
                    continue;
                }
                $children = $this->findWhere($relation->target, $relation->mappedBy . ' = ?', [$idValue]);
                foreach ($children as $child) {
                    $this->delete($child);
                }
            } elseif ($relation->type === 'manyToMany') {
                $ownerId = $this->extractIdValue($entity, 'id');
                if ($ownerId === null) {
                    continue;
                }
                $this->executeUpdate(
                    'DELETE FROM ' . $relation->joinTable . ' WHERE ' . $relation->joinColumn . ' = ?',
                    [$ownerId]
                );
                $items = $relation->property->getValue($entity);
                if (is_array($items)) {
                    foreach ($items as $item) {
                        if (is_object($item)) {
                            $this->delete($item);
                        }
                    }
                }
            }
        }
    }

    private function extractIdValue(object $entity, string $column): mixed {
        $meta = $this->meta(get_class($entity));
        foreach ($meta->fields as $field) {
            if ($field->column === $column || ($field->isId && $column === 'id')) {
                $value = $field->property->getValue($entity);
                return $this->hasValue($value) ? $value : null;
            }
        }
        return null;
    }

    private function setValueByColumn(object $entity, string $column, mixed $value): void {
        $meta = $this->meta(get_class($entity));
        foreach ($meta->fields as $field) {
            if ($field->column === $column) {
                $field->property->setValue($entity, $this->castValue($field->property, $value));
                return;
            }
        }
    }

    private function syncJoinTable(RelationMapping $relation, mixed $ownerId, array $items): void {
        $this->executeUpdate(
            'DELETE FROM ' . $relation->joinTable . ' WHERE ' . $relation->joinColumn . ' = ?',
            [$ownerId]
        );
        foreach ($items as $item) {
            if (!is_object($item)) {
                continue;
            }
            $this->save($item);
            $targetId = $this->extractIdValue($item, $relation->inverseJoinColumn);
            if ($targetId === null) {
                continue;
            }
            $this->executeUpdate(
                'INSERT INTO ' . $relation->joinTable . ' (' . $relation->joinColumn . ', ' . $relation->inverseJoinColumn . ') VALUES (?, ?)',
                [$ownerId, $targetId]
            );
        }
    }

    private function meta(string $className): EntityMetadata {
        if (!isset($this->metadata[$className])) {
            $this->metadata[$className] = EntityMetadata::fromClass($className);
            if ($this->cache->enabled()) {
                $this->cache->register($className, $this->metadata[$className], [], false, $this);
            }
        }
        return $this->metadata[$className];
    }

    private function queryRows(string $sql, array $params): array {
        $stmt = $this->connections->getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function mapRows(string $className, array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->mapRow($className, $row);
        }
        return $out;
    }

    private function mapRow(string $className, array $row): object {
        $meta = $this->meta($className);
        $entity = new $className();
        foreach ($meta->fields as $field) {
            if (!array_key_exists($field->column, $row)) {
                continue;
            }
            $value = $row[$field->column];
            $value = $this->fromDatabaseValue($field, $value);
            $field->property->setValue($entity, $this->castValue($field->property, $value));
        }
        return $entity;
    }

    public function mapRowWithPrefix(string $className, array $row, string $prefix): ?object {
        $meta = $this->meta($className);
        $entity = new $className();
        $hasData = false;
        foreach ($meta->fields as $field) {
            $key = $prefix . $field->column;
            if (!array_key_exists($key, $row)) {
                continue;
            }
            $value = $row[$key];
            if ($value !== null) {
                $hasData = true;
            }
            $value = $this->fromDatabaseValue($field, $value);
            $field->property->setValue($entity, $this->castValue($field->property, $value));
        }
        return $hasData ? $entity : null;
    }

    private function parseEqualityColumn(string $where): ?string {
        $matches = [];
        if (preg_match('/^\s*([a-zA-Z0-9_\.]+)\s*=\s*\?\s*$/', $where, $matches)) {
            $column = $matches[1];
            if (str_contains($column, '.')) {
                $parts = explode('.', $column);
                return $parts[count($parts) - 1];
            }
            return $column;
        }
        return null;
    }

    private function toDatabaseValue(FieldMapping $field, mixed $value): mixed {
        if ($value === null) {
            return null;
        }
        if ($field->json) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if ($this->isBooleanField($field)) {
            $normalized = $this->normalizeBooleanValue($value, $field->nullable);
            if ($normalized === null) {
                return null;
            }
            if ($this->config->driver === 'postgres') {
                return $normalized ? 1 : 0;
            }
            return $normalized;
        }
        $type = $field->property->getType();
        if ($type instanceof \ReflectionNamedType) {
            $typeName = $type->getName();
            if (isset($this->adapters[$typeName])) {
                return $this->adapters[$typeName]->toDatabase($value);
            }
        }
        return $value;
    }

    private function fromDatabaseValue(FieldMapping $field, mixed $value): mixed {
        if ($value === null) {
            return null;
        }
        if ($field->json) {
            return json_decode((string) $value, true);
        }
        $type = $field->property->getType();
        if ($type instanceof \ReflectionNamedType) {
            $typeName = $type->getName();
            if (isset($this->adapters[$typeName])) {
                return $this->adapters[$typeName]->fromDatabase($value);
            }
        }
        return $value;
    }

    private function castValue(\ReflectionProperty $property, mixed $value): mixed {
        $type = $property->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return $value;
        }
        $name = $type->getName();
        if ($value === null && $type->allowsNull()) {
            return null;
        }
        return match ($name) {
            'int' => (int) $value,
            'float' => (float) $value,
            'string' => (string) $value,
            'bool' => $this->normalizeBooleanValue($value, $type->allowsNull()),
            default => $value,
        };
    }

    private function isBooleanField(FieldMapping $field): bool {
        if ($field->typeOverride !== '') {
            $type = strtolower($field->typeOverride);
            if (str_contains($type, 'bool') || str_contains($type, 'tinyint(1)')) {
                return true;
            }
        }
        $type = $field->property->getType();
        return $type instanceof \ReflectionNamedType && $type->getName() === 'bool';
    }

    private function normalizeBooleanValue(mixed $value, bool $nullable): ?bool {
        if ($value === null) {
            return $nullable ? null : false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            $trimmed = strtolower(trim($value));
            if ($trimmed === '') {
                return $nullable ? null : false;
            }
            if (in_array($trimmed, ['1', 'true', 't', 'yes', 'y', 'on'], true)) {
                return true;
            }
            if (in_array($trimmed, ['0', 'false', 'f', 'no', 'n', 'off'], true)) {
                return false;
            }
        }
        return (bool) $value;
    }

    private function hasValue(mixed $value): bool {
        if ($value === null) {
            return false;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return true;
    }

    private function dsn(): string {
        if ($this->config->driver === 'postgres') {
            return sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $this->config->host,
                $this->config->port,
                $this->config->database
            );
        }
        return sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $this->config->host,
            $this->config->port,
            $this->config->database
        );
    }

    private function executeUpdate(string $sql, array $params): int {
        $stmt = $this->connections->getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * @param object[] $entities
     */
    private function batchLoadRelation(array $entities, EntityMetadata $sourceMeta, RelationMapping $relation): void {
        if ($relation->type === 'manyToOne' || ($relation->type === 'oneToOne' && $relation->mappedBy === '')) {
            $this->batchLoadToOne($entities, $sourceMeta, $relation);
            return;
        }
        if ($relation->type === 'oneToOne' && $relation->mappedBy !== '') {
            $this->batchLoadOneToOneMapped($entities, $sourceMeta, $relation);
            return;
        }
        if ($relation->type === 'oneToMany') {
            $this->batchLoadOneToMany($entities, $sourceMeta, $relation);
            return;
        }
        if ($relation->type === 'manyToMany') {
            $this->batchLoadManyToMany($entities, $sourceMeta, $relation);
        }
    }

    /**
     * @param object[] $entities
     */
    private function batchLoadToOne(array $entities, EntityMetadata $sourceMeta, RelationMapping $relation): void {
        if ($relation->joinColumn === '') {
            return;
        }
        $keys = [];
        foreach ($entities as $entity) {
            $value = $this->valueByColumn($entity, $relation->joinColumn);
            if ($value !== null) {
                $keys[] = $value;
            }
        }
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return;
        }
        $targetMeta = $this->meta($relation->target);
        $placeholder = implode(', ', array_fill(0, count($keys), '?'));
        $rows = $this->fetchRows(
            'SELECT * FROM ' . $targetMeta->table . ' WHERE ' . $relation->referencedColumn . ' IN (' . $placeholder . ')',
            $keys
        );
        $targets = $this->mapRowsFor($relation->target, $rows);
        $this->cachePutAll($relation->target, $targets);
        $byKey = [];
        foreach ($targets as $target) {
            $key = $this->valueByColumn($target, $relation->referencedColumn);
            if ($key !== null) {
                $byKey[(string) $key] = $target;
            }
        }
        foreach ($entities as $entity) {
            $key = $this->valueByColumn($entity, $relation->joinColumn);
            $relation->property->setValue($entity, $key !== null ? ($byKey[(string) $key] ?? null) : null);
            $this->markRelationLoaded($entity, $relation->property->getName());
        }
    }

    /**
     * @param object[] $entities
     */
    private function batchLoadOneToOneMapped(array $entities, EntityMetadata $sourceMeta, RelationMapping $relation): void {
        if ($sourceMeta->idField === null) {
            return;
        }
        $ids = [];
        foreach ($entities as $entity) {
            $id = $sourceMeta->idField->property->getValue($entity);
            if ($this->hasValue($id)) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        $targetMeta = $this->meta($relation->target);
        $placeholder = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $this->fetchRows(
            'SELECT * FROM ' . $targetMeta->table . ' WHERE ' . $relation->mappedBy . ' IN (' . $placeholder . ')',
            $ids
        );
        $targets = $this->mapRowsFor($relation->target, $rows);
        $this->cachePutAll($relation->target, $targets);
        $byOwner = [];
        foreach ($targets as $target) {
            $ownerId = $this->valueByColumn($target, $relation->mappedBy);
            if ($ownerId !== null) {
                $byOwner[(string) $ownerId] = $target;
            }
        }
        foreach ($entities as $entity) {
            $id = $sourceMeta->idField->property->getValue($entity);
            $relation->property->setValue($entity, $id !== null ? ($byOwner[(string) $id] ?? null) : null);
            $this->markRelationLoaded($entity, $relation->property->getName());
        }
    }

    /**
     * @param object[] $entities
     */
    private function batchLoadOneToMany(array $entities, EntityMetadata $sourceMeta, RelationMapping $relation): void {
        if ($sourceMeta->idField === null) {
            return;
        }
        $ids = [];
        foreach ($entities as $entity) {
            $id = $sourceMeta->idField->property->getValue($entity);
            if ($this->hasValue($id)) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        $targetMeta = $this->meta($relation->target);
        $placeholder = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $this->fetchRows(
            'SELECT * FROM ' . $targetMeta->table . ' WHERE ' . $relation->mappedBy . ' IN (' . $placeholder . ')',
            $ids
        );
        $targets = $this->mapRowsFor($relation->target, $rows);
        $this->cachePutAll($relation->target, $targets);
        $grouped = [];
        foreach ($targets as $target) {
            $ownerId = $this->valueByColumn($target, $relation->mappedBy);
            if ($ownerId !== null) {
                $grouped[(string) $ownerId][] = $target;
            }
        }
        foreach ($entities as $entity) {
            $id = $sourceMeta->idField->property->getValue($entity);
            $relation->property->setValue($entity, $id !== null ? ($grouped[(string) $id] ?? []) : []);
            $this->markRelationLoaded($entity, $relation->property->getName());
        }
    }

    /**
     * @param object[] $entities
     */
    private function batchLoadManyToMany(array $entities, EntityMetadata $sourceMeta, RelationMapping $relation): void {
        if ($sourceMeta->idField === null) {
            return;
        }
        $ids = [];
        foreach ($entities as $entity) {
            $id = $sourceMeta->idField->property->getValue($entity);
            if ($this->hasValue($id)) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        $placeholder = implode(', ', array_fill(0, count($ids), '?'));
        $joinRows = $this->fetchRows(
            'SELECT ' . $relation->joinColumn . ', ' . $relation->inverseJoinColumn
            . ' FROM ' . $relation->joinTable
            . ' WHERE ' . $relation->joinColumn . ' IN (' . $placeholder . ')',
            $ids
        );
        if ($joinRows === []) {
            foreach ($entities as $entity) {
                $relation->property->setValue($entity, []);
            }
            return;
        }
        $ownerToTargets = [];
        $targetIds = [];
        foreach ($joinRows as $row) {
            $ownerId = (string) $row[$relation->joinColumn];
            $targetId = $row[$relation->inverseJoinColumn];
            $ownerToTargets[$ownerId][] = $targetId;
            $targetIds[] = $targetId;
        }
        $targetIds = array_values(array_unique($targetIds));
        $targetMeta = $this->meta($relation->target);
        $targetIdColumn = $targetMeta->idField?->column ?? 'id';
        $targetPlaceholder = implode(', ', array_fill(0, count($targetIds), '?'));
        $targetRows = $this->fetchRows(
            'SELECT * FROM ' . $targetMeta->table . ' WHERE ' . $targetIdColumn . ' IN (' . $targetPlaceholder . ')',
            $targetIds
        );
        $targets = $this->mapRowsFor($relation->target, $targetRows);
        $this->cachePutAll($relation->target, $targets);
        $targetMap = [];
        foreach ($targets as $target) {
            $key = $this->valueByColumn($target, $targetIdColumn);
            if ($key !== null) {
                $targetMap[(string) $key] = $target;
            }
        }
        foreach ($entities as $entity) {
            $id = $sourceMeta->idField->property->getValue($entity);
            if ($id === null) {
                $relation->property->setValue($entity, []);
                $this->markRelationLoaded($entity, $relation->property->getName());
                continue;
            }
            $list = [];
            foreach ($ownerToTargets[(string) $id] ?? [] as $targetId) {
                $target = $targetMap[(string) $targetId] ?? null;
                if ($target !== null) {
                    $list[] = $target;
                }
            }
            $relation->property->setValue($entity, $list);
            $this->markRelationLoaded($entity, $relation->property->getName());
        }
    }

    private function updateDirectInternal(object $entity): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        $idValue = $meta->idField->property->getValue($entity);
        if (!$this->hasValue($idValue)) {
            throw new \RuntimeException('Entity id is required for update');
        }
        $sets = [];
        $values = [];
        foreach ($meta->fields as $field) {
            if ($field->isId) {
                continue;
            }
            $sets[] = $field->column . ' = ?';
            $values[] = $this->toDatabaseValue($field, $field->property->getValue($entity));
        }
        $values[] = $idValue;
        $sql = 'UPDATE ' . $meta->table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $meta->idField->column . ' = ?';
        $this->executeUpdate($sql, $values);
    }

    private function deleteDirectInternal(object $entity): void {
        $meta = $this->meta(get_class($entity));
        if ($meta->idField === null) {
            throw new \RuntimeException('Entity has no Id field');
        }
        $idValue = $meta->idField->property->getValue($entity);
        if (!$this->hasValue($idValue)) {
            throw new \RuntimeException('Entity id is required for delete');
        }
        $sql = 'DELETE FROM ' . $meta->table . ' WHERE ' . $meta->idField->column . ' = ?';
        $this->executeUpdate($sql, [$idValue]);
    }
}
