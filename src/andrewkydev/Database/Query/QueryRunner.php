<?php

declare(strict_types=1);

namespace andrewkydev\Database\Query;

use andrewkydev\Database\Config\DatabaseConfig;
use andrewkydev\Database\Connection\ConnectionManager;
use pocketmine\Server;

final class QueryRunner {
    private string $dsn;
    private string $username;
    private string $password;

    public function __construct(private ConnectionManager $connections, DatabaseConfig $config) {
        $this->dsn = $this->buildDsn($config);
        $this->username = $config->username;
        $this->password = $config->password;
    }

    public function execute(string $sql, array $params = []): int {
        $stmt = $this->connections->getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function query(string $sql, array $params = [], ?callable $mapper = null): array {
        $stmt = $this->connections->getConnection()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if ($mapper === null) {
            return $rows;
        }
        $mapped = [];
        foreach ($rows as $row) {
            $mapped[] = $mapper($row);
        }
        return $mapped;
    }

    public function executeAsync(string $sql, array $params, callable $onSuccess, ?callable $onError = null): void {
        $task = new SqlTask($this->dsn, $this->username, $this->password, $sql, $params, false);
        $task->onResult($onSuccess, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    public function queryAsync(string $sql, array $params, callable $onSuccess, ?callable $onError = null): void {
        $task = new SqlTask($this->dsn, $this->username, $this->password, $sql, $params, true);
        $task->onResult($onSuccess, $onError);
        Server::getInstance()->getAsyncPool()->submitTask($task);
    }

    private function buildDsn(DatabaseConfig $config): string {
        if ($config->driver === 'postgres') {
            return sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $config->host,
                $config->port,
                $config->database
            );
        }
        return sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config->host,
            $config->port,
            $config->database
        );
    }
}
