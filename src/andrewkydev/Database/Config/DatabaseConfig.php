<?php

declare(strict_types=1);

namespace andrewkydev\Database\Config;

final class DatabaseConfig {
    public function __construct(
        public string $driver,
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
        public bool $persistent,
        public int $timeoutSeconds,
        public int $poolSize,
        public bool $cacheEnabled,
        public bool $cacheWriteBehind,
        public int $cacheFlushIntervalSeconds,
        public int $cacheMaxDirty,
        public int $cacheTtlSeconds,
        public int $cacheMaxEntries,
        public int $cachePreloadBatchSize,
        public int $cachePreloadDelayTicks,
        public bool $cachePreloadAsync,
        public bool $migrationsEnabled,
        public string $migrationsTable
    ) {
    }
}
