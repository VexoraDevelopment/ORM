<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Cache;

use andrewkydev\Database\Config\DatabaseConfig;
use andrewkydev\Database\ORM\EntityManager;
use andrewkydev\Database\ORM\EntityMetadata;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\TaskHandler;

final class CacheManager {
    /** @var array<string, EntityCache> */
    private array $caches = [];
    /** @var array<int, array{op: string, entity: object, class: string}> */
    private array $dirty = [];
    private ?PluginBase $plugin = null;
    private ?TaskHandler $flushTask = null;

    public function __construct(private readonly DatabaseConfig $config) {
    }

    public function attachPlugin(PluginBase $plugin, EntityManager $orm): void {
        $this->plugin = $plugin;
        if ($this->config->cacheEnabled && $this->config->cacheWriteBehind) {
            $interval = max(1, $this->config->cacheFlushIntervalSeconds) * 20;
            $this->flushTask = $plugin->getScheduler()->scheduleRepeatingTask(
                new CacheFlushTask($this, $orm),
                $interval
            );
        }
    }

    public function enabled(): bool {
        return $this->config->cacheEnabled;
    }

    public function writeBehind(): bool {
        return $this->config->cacheWriteBehind;
    }

    /**
     * @param string[] $keyColumns
     */
    public function register(string $className, EntityMetadata $meta, array $keyColumns, bool $preload, EntityManager $orm): void {
        $keys = $keyColumns !== [] ? $keyColumns : $this->defaultKeyColumns($meta);
        $this->caches[$className] = new EntityCache(
            $className,
            $meta,
            $keys,
            $this->config->cacheTtlSeconds,
            $this->config->cacheMaxEntries
        );

        if ($preload && $this->plugin !== null) {
            $batchSize = max(1, $this->config->cachePreloadBatchSize);
            $delay = max(1, $this->config->cachePreloadDelayTicks);
            if ($this->config->cachePreloadAsync) {
                $this->plugin->getScheduler()->scheduleRepeatingTask(
                    new CachePreloadAsyncTask($className, $orm, $this, $batchSize),
                    $delay
                );
            } else {
                $this->plugin->getScheduler()->scheduleRepeatingTask(
                    new CachePreloadTask($className, $orm, $this, $batchSize),
                    $delay
                );
            }
        }
    }

    public function get(string $className, string $column, mixed $value): ?object {
        if (!isset($this->caches[$className])) {
            return null;
        }
        return $this->caches[$className]->get($column, $value);
    }

    public function cacheFor(string $className): ?EntityCache {
        return $this->caches[$className] ?? null;
    }

    public function put(string $className, object $entity): void {
        if (!isset($this->caches[$className])) {
            return;
        }
        $this->caches[$className]->put($entity);
    }

    public function remove(string $className, object $entity): void {
        if (!isset($this->caches[$className])) {
            return;
        }
        $this->caches[$className]->remove($entity);
    }

    public function queueUpdate(string $className, object $entity, EntityManager $orm): void {
        $this->dirty[] = ['op' => 'update', 'entity' => $entity, 'class' => $className];
        if (count($this->dirty) >= $this->config->cacheMaxDirty) {
            $this->flushNow($orm);
        }
    }

    public function queueDelete(string $className, object $entity, EntityManager $orm): void {
        $this->dirty[] = ['op' => 'delete', 'entity' => $entity, 'class' => $className];
        if (count($this->dirty) >= $this->config->cacheMaxDirty) {
            $this->flushNow($orm);
        }
    }

    public function flush(EntityManager $orm): void {
        if ($this->dirty === []) {
            return;
        }
        $batch = $this->dirty;
        $this->dirty = [];
        foreach ($batch as $entry) {
            if ($entry['op'] === 'update') {
                $orm->updateDirect($entry['entity']);
            } elseif ($entry['op'] === 'delete') {
                $orm->deleteDirect($entry['entity']);
            }
        }
    }

    public function flushNow(EntityManager $orm): void {
        if ($this->plugin === null) {
            return;
        }
        $plugin = $this->plugin;
        $plugin->getScheduler()->scheduleDelayedTask(
            new CacheFlushTask($this, $orm),
            1
        );
    }

    /**
     * @return string[]
     */
    private function defaultKeyColumns(EntityMetadata $meta): array {
        $columns = [];
        if ($meta->cacheKeyColumns !== []) {
            return $meta->cacheKeyColumns;
        }
        if ($meta->idField !== null) {
            $columns[] = $meta->idField->column;
        }
        foreach ($meta->fields as $field) {
            if ($field->unique) {
                $columns[] = $field->column;
            }
        }
        return array_values(array_unique($columns));
    }
}
