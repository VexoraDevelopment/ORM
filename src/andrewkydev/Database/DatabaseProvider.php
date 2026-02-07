<?php

declare(strict_types=1);

namespace andrewkydev\Database;

final class DatabaseProvider {
    private static ?DatabaseApi $api = null;

    public static function set(?DatabaseApi $api): void {
        self::$api = $api;
    }

    public static function get(): DatabaseApi {
        if (self::$api === null) {
            throw new \RuntimeException('DatabaseApi is not initialized');
        }
        return self::$api;
    }
}
