<?php

declare(strict_types=1);

namespace andrewkydev\Database\Query;

final class AsyncCallbackRegistry {
    /** @var array<string, array{0: callable, 1: callable|null}> */
    private static array $callbacks = [];

    public static function register(callable $onSuccess, ?callable $onError = null): string {
        $id = bin2hex(random_bytes(8));
        self::$callbacks[$id] = [$onSuccess, $onError];
        return $id;
    }

    public static function pop(string $id): ?array {
        if (!isset(self::$callbacks[$id])) {
            return null;
        }
        $entry = self::$callbacks[$id];
        unset(self::$callbacks[$id]);
        return $entry;
    }
}
