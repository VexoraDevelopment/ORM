<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Cache;

use andrewkydev\Database\ORM\EntityManager;
use pocketmine\scheduler\Task;

final class CachePreloadAsyncTask extends Task {
    private int $offset = 0;
    private bool $inFlight = false;

    public function __construct(
        private readonly string        $className,
        private readonly EntityManager $orm,
        private readonly CacheManager  $cache,
        private readonly int $batchSize
    ) {
    }

    public function onRun(): void {
        if ($this->inFlight) {
            return;
        }
        $idColumn = null;
        foreach ($this->orm->metaFor($this->className)->fields as $field) {
            if ($field->isId) {
                $idColumn = $field->column;
                break;
            }
        }
        $orderBy = $idColumn !== null ? $idColumn . ' ASC' : '';
        $table = $this->orm->tableFor($this->className);
        $sql = 'SELECT * FROM ' . $table;
        if ($orderBy !== '') {
            $sql .= ' ORDER BY ' . $orderBy;
        }
        $sql .= ' LIMIT ' . $this->batchSize . ' OFFSET ' . $this->offset;
        $this->inFlight = true;

        $this->orm->runSqlAsync($sql, [], true, function (array $rows): void {
            $this->inFlight = false;
            if ($rows === []) {
                $this->getHandler()?->cancel();
                return;
            }
            $entities = $this->orm->mapRowsFor($this->className, $rows);
            $this->orm->cachePutAll($this->className, $entities);
            $this->offset += count($rows);
        }, function (): void {
            $this->inFlight = false;
        });
    }
}
