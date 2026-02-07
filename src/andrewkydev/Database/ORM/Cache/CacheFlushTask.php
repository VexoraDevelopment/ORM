<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM\Cache;

use andrewkydev\Database\ORM\EntityManager;
use pocketmine\scheduler\Task;

final class CacheFlushTask extends Task {
    public function __construct(
        private readonly CacheManager $cache,
        private readonly EntityManager $orm
    ) {
    }

    public function onRun(): void {
        $this->cache->flush($this->orm);
    }
}
