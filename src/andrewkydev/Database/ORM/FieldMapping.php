<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

final class FieldMapping {
    public function __construct(
        public \ReflectionProperty $property,
        public string $column,
        public bool $nullable,
        public int $length,
        public bool $unique,
        public string $typeOverride,
        public bool $isId,
        public bool $autoIncrement,
        public bool $json,
        public bool $cacheKey
    ) {
        $this->property->setAccessible(true);
    }
}
