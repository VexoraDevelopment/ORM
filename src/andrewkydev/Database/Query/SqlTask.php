<?php

declare(strict_types=1);

namespace andrewkydev\Database\Query;

use pocketmine\scheduler\AsyncTask;

final class SqlTask extends AsyncTask {
    private string $dsn;
    private string $username;
    private string $password;
    private string $sql;
    private array $params;
    private bool $fetchAll;
    private string $callbackId;

    public function __construct(string $dsn, string $username, string $password, string $sql, array $params, bool $fetchAll) {
        $this->dsn = $dsn;
        $this->username = $username;
        $this->password = $password;
        $this->sql = $sql;
        $this->params = $params;
        $this->fetchAll = $fetchAll;
    }

    public function onResult(callable $onSuccess, ?callable $onError = null): void {
        $this->callbackId = AsyncCallbackRegistry::register($onSuccess, $onError);
    }

    public function __serialize(): array {
        return [
            'dsn' => $this->dsn,
            'username' => $this->username,
            'password' => $this->password,
            'sql' => $this->sql,
            'params' => $this->params,
            'fetchAll' => $this->fetchAll,
            'callbackId' => $this->callbackId,
        ];
    }

    public function __unserialize(array $data): void {
        $this->dsn = $data['dsn'];
        $this->username = $data['username'];
        $this->password = $data['password'];
        $this->sql = $data['sql'];
        $this->params = $data['params'];
        $this->fetchAll = $data['fetchAll'];
        $this->callbackId = $data['callbackId'];
    }

    public function onRun(): void {
        try {
            $pdo = new \PDO($this->dsn, $this->username, $this->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $stmt = $pdo->prepare($this->sql);
            $stmt->execute($this->params);
            if ($this->fetchAll) {
                $this->setResult(['ok' => true, 'rows' => $stmt->fetchAll()]);
            } else {
                $this->setResult(['ok' => true, 'rows' => $stmt->rowCount()]);
            }
        } catch (\Throwable $e) {
            $this->setResult(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    public function onCompletion(): void {
        $result = $this->getResult();
        if (!is_array($result)) {
            return;
        }
        $callbacks = AsyncCallbackRegistry::pop($this->callbackId);
        if ($callbacks === null) {
            return;
        }
        [$onSuccess, $onError] = $callbacks;
        if ($result['ok'] === true) {
            $onSuccess($result['rows']);
            return;
        }
        if ($onError !== null) {
            $onError($result['error'] ?? 'Unknown error');
        }
    }
}
