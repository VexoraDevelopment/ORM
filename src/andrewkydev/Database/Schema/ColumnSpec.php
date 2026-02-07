<?php

declare(strict_types=1);

namespace andrewkydev\Database\Schema;

final class ColumnSpec {
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable = true,
        public ?string $default = null,
        public bool $autoIncrement = false,
        public bool $primaryKey = false
    ) {
    }
}
