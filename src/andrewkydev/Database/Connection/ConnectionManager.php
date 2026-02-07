<?php

declare(strict_types=1);

namespace andrewkydev\Database\Connection;

use andrewkydev\Database\Config\DatabaseConfig;

final class ConnectionManager {
    /** @var \PDO[] */
    private array $pool = [];
    private int $cursor = 0;

    public function __construct(private DatabaseConfig $config) {
        $this->initialize();
    }

    public function getConnection(): \PDO {
        if ($this->pool === []) {
            throw new \RuntimeException('No database connections available');
        }
        $conn = $this->pool[$this->cursor];
        $this->cursor = ($this->cursor + 1) % count($this->pool);
        return $conn;
    }

    public function close(): void {
        $this->pool = [];
        $this->cursor = 0;
    }

    private function initialize(): void {
        $size = max(1, $this->config->poolSize);
        for ($i = 0; $i < $size; $i++) {
            $this->pool[] = $this->createConnection();
        }
    }

    private function createConnection(): \PDO {
        $dsn = $this->dsn();
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_TIMEOUT => $this->config->timeoutSeconds,
            \PDO::ATTR_PERSISTENT => $this->config->persistent,
        ];
        return new \PDO($dsn, $this->config->username, $this->config->password, $options);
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
}
