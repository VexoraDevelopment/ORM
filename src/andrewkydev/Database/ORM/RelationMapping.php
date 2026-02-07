<?php

declare(strict_types=1);

namespace andrewkydev\Database\ORM;

final class RelationMapping {
    public function __construct(
        public \ReflectionProperty $property,
        public string $type,
        public string $target,
        public string $mappedBy = '',
        public string $joinColumn = '',
        public string $referencedColumn = 'id',
        public string $joinTable = '',
        public string $inverseJoinColumn = '',
        public bool $cascadePersist = false,
        public bool $cascadeRemove = false,
        public bool $lazy = true
    ) {
        $this->property->setAccessible(true);
    }
}
