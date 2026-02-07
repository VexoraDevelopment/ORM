<?php

declare(strict_types=1);

namespace andrewkydev\Database\Config;

use pocketmine\utils\Config;

final class DatabaseConfigLoader {
    public static function load(Config $config): DatabaseConfig {
        $driver = strtolower((string) $config->get('driver', 'postgres'));
        $host = (string) $config->get('host', '127.0.0.1');
        $port = (int) $config->get('port', $driver === 'postgres' ? 5432 : 3306);
        $database = (string) $config->get('database', 'primalix');
        $username = (string) $config->get('username', 'postgres');
        $password = (string) $config->get('password', '');

        $options = (array) $config->get('options', []);
        $persistent = (bool) ($options['persistent'] ?? false);
        $timeoutSeconds = (int) ($options['timeoutSeconds'] ?? 10);

        $pool = (array) $config->get('pool', []);
        $poolSize = (int) ($pool['size'] ?? 4);

        $cache = (array) $config->get('cache', []);
        $cacheEnabled = (bool) ($cache['enabled'] ?? true);
        $cacheWriteBehind = (bool) ($cache['writeBehind'] ?? true);
        $cacheFlushIntervalSeconds = (int) ($cache['flushIntervalSeconds'] ?? 10);
        $cacheMaxDirty = (int) ($cache['maxDirty'] ?? 100);
        $cacheTtlSeconds = (int) ($cache['ttlSeconds'] ?? 0);
        $cacheMaxEntries = (int) ($cache['maxEntries'] ?? 0);
        $cachePreloadBatchSize = (int) ($cache['preloadBatchSize'] ?? 20);
        $cachePreloadDelayTicks = (int) ($cache['preloadDelayTicks'] ?? 20);
        $cachePreloadAsync = (bool) ($cache['preloadAsync'] ?? true);

        $migrations = (array) $config->get('migrations', []);
        $migrationsEnabled = (bool) ($migrations['enabled'] ?? true);
        $migrationsTable = (string) ($migrations['table'] ?? 'db_migrations');

        return new DatabaseConfig(
            $driver,
            $host,
            $port,
            $database,
            $username,
            $password,
            $persistent,
            $timeoutSeconds,
            $poolSize,
            $cacheEnabled,
            $cacheWriteBehind,
            $cacheFlushIntervalSeconds,
            $cacheMaxDirty,
            $cacheTtlSeconds,
            $cacheMaxEntries,
            $cachePreloadBatchSize,
            $cachePreloadDelayTicks,
            $cachePreloadAsync,
            $migrationsEnabled,
            $migrationsTable
        );
    }
}
