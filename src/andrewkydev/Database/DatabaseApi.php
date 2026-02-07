<?php

declare(strict_types=1);

namespace andrewkydev\Database;

use andrewkydev\Database\Config\DatabaseConfig;
use andrewkydev\Database\Connection\ConnectionManager;
use andrewkydev\Database\Migration\MigrationManager;
use andrewkydev\Database\ORM\EntityManager;
use andrewkydev\Database\Query\QueryRunner;
use andrewkydev\Database\Schema\SchemaManager;

final class DatabaseApi {
    public function __construct(
        private SchemaManager $schema,
        private QueryRunner $query,
        private EntityManager $orm,
        private ConnectionManager $connections,
        private DatabaseConfig $config,
        private MigrationManager $migrations
    ) {
    }

    public function schema(): SchemaManager {
        return $this->schema;
    }

    public function query(): QueryRunner {
        return $this->query;
    }

    public function orm(): EntityManager {
        return $this->orm;
    }

    public function config(): DatabaseConfig {
        return $this->config;
    }

    public function migrations(): MigrationManager {
        return $this->migrations;
    }

    public function close(): void {
        if ($this->orm->cache()->enabled()) {
            $this->orm->cache()->flush($this->orm);
        }
        $this->connections->close();
    }
}
