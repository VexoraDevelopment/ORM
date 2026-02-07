<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Cache;

use andrewkydev\Database\ORM\EntityManager;
use pocketmine\scheduler\Task;

final class CachePreloadTask extends Task {
    private int $offset = 0;

    public function __construct(
        private readonly string        $className,
        private readonly EntityManager $orm,
        private readonly CacheManager  $cache,
        private readonly int           $batchSize
    ) {
    }

    public function onRun(): void {
        $orderBy = '';
        $idColumn = null;
        foreach ($this->orm->metaFor($this->className)->fields as $field) {
            if ($field->isId) {
                $idColumn = $field->column;
                break;
            }
        }
        if ($idColumn !== null) {
            $orderBy = $idColumn . ' ASC';
        }
        $rows = $this->orm->findWhere($this->className, '', [], $orderBy, $this->batchSize, $this->offset);
        if ($rows === []) {
            $this->getHandler()?->cancel();
            return;
        }
        foreach ($rows as $entity) {
            $this->cache->put($this->className, $entity);
        }
        $this->offset += count($rows);
    }
}
